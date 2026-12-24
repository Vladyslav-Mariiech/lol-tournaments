<?php

declare(strict_types=1);

namespace App\Service\Bracket;

use App\Entity\ChampionDraftSession;
use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentMatch;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;

final class BracketStateBuilder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RankTierResolver $rankResolver,
        private readonly BracketGeneratorService $generatorService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Tournament $tournament, ?User $viewer = null, bool $canManage = false): array
    {
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC', 'id' => 'ASC']
        );

        $picks = $this->em->getRepository(DraftPick::class)->findBy(
            ['tournament' => $tournament],
            ['pickNumber' => 'ASC']
        );

        $openPicksCount = 0;
        $picksByTeam = [];
        foreach ($picks as $p) {
            if ($p->getRegistration() === null) {
                $openPicksCount++;
            } else {
                $picksByTeam[$p->getTeam()->getId()][] = $p;
            }
        }

        $bracket = $this->generatorService->getOrInitBracket($tournament);

        $teamCardsById = [];
        foreach ($teams as $team) {
            $tid = (int) $team->getId();
            $teamPicks = $picksByTeam[$tid] ?? [];
            $totalCost = $team->getCaptainCost();
            $tierSum = $this->rankResolver->getTierOrder($team->getCaptain()?->getLolRank());

            $roster = [];
            if ($team->getCaptain() !== null) {
                $roster[] = $this->formatMember($team->getCaptain(), $team->getCaptainCost(), true);
            }

            foreach ($teamPicks as $p) {
                $totalCost += $p->getCost();
                $reg = $p->getRegistration();
                if ($reg !== null) {
                    $tierSum += $this->rankResolver->getTierOrder($reg->getLolRank());
                    $roster[] = $this->formatMember($reg, $p->getCost(), false);
                }
            }

            $memberCount = max(1, count($roster));
            $teamCardsById[$tid] = [
                'id' => $tid,
                'name' => $team->getName(),
                'draftSeedOrder' => $team->getSeedOrder(),
                'captainCost' => $team->getCaptainCost(),
                'totalCost' => $totalCost,
                'avgTierOrder' => round($tierSum / $memberCount, 2),
                'captain' => $team->getCaptain() !== null
                    ? $this->formatMember($team->getCaptain(), $team->getCaptainCost(), true)
                    : null,
                'roster' => $roster,
            ];
        }

        $seededTeams = [];
        if ($bracket !== null) {
            $seedIndex = 1;
            foreach ($bracket->getSeedTeamIds() as $tid) {
                if (isset($teamCardsById[$tid])) {
                    $seededTeams[] = [
                        ...$teamCardsById[$tid],
                        'seed' => $seedIndex++,
                    ];
                }
            }
        }

        $matchesData = [];
        if ($bracket !== null && $bracket->getStatus() !== 'seeding') {
            $matches = $this->em->getRepository(TournamentMatch::class)->findBy(
                ['bracket' => $bracket],
                ['displayOrder' => 'ASC']
            );

            $draftSessionsByMatchId = [];
            if ($matches !== []) {
                $sessions = $this->em->getRepository(ChampionDraftSession::class)->findBy([
                    'tournamentMatch' => $matches,
                ]);
                foreach ($sessions as $s) {
                    $mid = $s->getTournamentMatch()?->getId();
                    if ($mid !== null) {
                        $draftSessionsByMatchId[$mid] = $s;
                    }
                }
            }

            foreach ($matches as $m) {
                $teamA = $m->getTeamA();
                $teamB = $m->getTeamB();
                $winner = $m->getWinner();
                $draftSession = $draftSessionsByMatchId[(int) $m->getId()] ?? null;

                $matchesData[] = [
                    'id' => $m->getId(),
                    'stage' => $m->getStage(),
                    'roundNumber' => $m->getRoundNumber(),
                    'matchNumber' => $m->getMatchNumber(),
                    'displayOrder' => $m->getDisplayOrder(),
                    'bestOf' => $m->getBestOf(),
                    'status' => $m->getStatus(),
                    'isBye' => $m->isBye(),
                    'byeSlotA' => $m->isByeSlotA(),
                    'byeSlotB' => $m->isByeSlotB(),
                    'seedA' => $m->getSeedA(),
                    'seedB' => $m->getSeedB(),
                    'scoreA' => $m->getScoreA(),
                    'scoreB' => $m->getScoreB(),
                    'teamA' => $teamA ? ($teamCardsById[(int) $teamA->getId()] ?? null) : null,
                    'teamB' => $teamB ? ($teamCardsById[(int) $teamB->getId()] ?? null) : null,
                    'winnerId' => $winner?->getId(),
                    'nextWinnerMatchId' => $m->getNextWinnerMatch()?->getId(),
                    'nextWinnerSlot' => $m->getNextWinnerSlot(),
                    'nextLoserMatchId' => $m->getNextLoserMatch()?->getId(),
                    'nextLoserSlot' => $m->getNextLoserSlot(),
                    'completedAt' => $m->getCompletedAt()?->format(\DateTimeInterface::ATOM),
                    'drafter' => $draftSession !== null ? $this->formatDrafterSummary($draftSession, $this->canViewMatchDrafter($m, $teamCardsById, $viewer, $canManage)) : null,
                ];
            }
        }

        return [
            'tournament' => [
                'id' => $tournament->getId(),
                'name' => $tournament->getName(),
                'status' => $tournament->getStatus(),
                'format' => $tournament->getFormat() ?? '5v5',
                'draftMode' => $tournament->getDraftMode(),
                'teamBudget' => $tournament->getTeamBudget() ?? 30,
            ],
            'draftReady' => count($teams) >= 2 && $openPicksCount === 0,
            'hasTeams' => count($teams) >= 2,
            'bracket' => $bracket !== null ? [
                'id' => $bracket->getId(),
                'format' => $bracket->getFormat(),
                'thirdPlaceMatch' => $bracket->hasThirdPlaceMatch(),
                'seedingMode' => $bracket->getSeedingMode(),
                'status' => $bracket->getStatus(),
                'champion' => $bracket->getChampionTeam()
                    ? ($teamCardsById[(int) $bracket->getChampionTeam()->getId()] ?? null)
                    : null,
                'runnerUp' => $bracket->getRunnerUpTeam()
                    ? ($teamCardsById[(int) $bracket->getRunnerUpTeam()->getId()] ?? null)
                    : null,
                'thirdPlace' => $bracket->getThirdPlaceTeam()
                    ? ($teamCardsById[(int) $bracket->getThirdPlaceTeam()->getId()] ?? null)
                    : null,
            ] : null,
            'seededTeams' => $seededTeams,
            'matches' => $matchesData,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param array<int, array<string, mixed>> $teamCardsById
     */
    private function canViewMatchDrafter(
        TournamentMatch $match,
        array $teamCardsById,
        ?User $viewer,
        bool $canManage,
    ): bool {
        if ($canManage || $match->getStatus() === 'completed') {
            return true;
        }
        $uid = $viewer?->getId();
        if ($uid === null) {
            return false;
        }
        foreach ([$match->getTeamA(), $match->getTeamB()] as $team) {
            $tid = $team?->getId();
            if ($tid === null || !isset($teamCardsById[$tid])) {
                continue;
            }
            $card = $teamCardsById[$tid];
            if (($card['captain']['userId'] ?? null) === $uid) {
                return true;
            }
            foreach ($card['roster'] ?? [] as $member) {
                if (($member['userId'] ?? null) === $uid) {
                    return true;
                }
            }
        }
        return false;
    }

    private function formatDrafterSummary(ChampionDraftSession $session, bool $canView = true): array
    {
        if (!$canView) {
            return [
                'slug' => $session->getSlug(),
                'mode' => $session->getMode(),
                'status' => $session->getStatus(),
                'gamesCount' => $session->getGamesCount(),
                'restricted' => true,
                'games' => [],
            ];
        }

        $games = [];
        foreach ($session->getGames() as $g) {
            $games[] = [
                'gameNumber' => (int) ($g['gameNumber'] ?? 1),
                'blueTeam' => (string) ($g['blueTeam'] ?? 'team1'),
                'redTeam' => (string) ($g['redTeam'] ?? 'team2'),
                'status' => (string) ($g['status'] ?? 'waiting_ready'),
                'blueBans' => is_array($g['blueBans'] ?? null) ? $g['blueBans'] : [],
                'redBans' => is_array($g['redBans'] ?? null) ? $g['redBans'] : [],
                'bluePicks' => is_array($g['bluePicks'] ?? null) ? $g['bluePicks'] : [],
                'redPicks' => is_array($g['redPicks'] ?? null) ? $g['redPicks'] : [],
            ];
        }

        return [
            'slug' => $session->getSlug(),
            'mode' => $session->getMode(),
            'status' => $session->getStatus(),
            'gamesCount' => $session->getGamesCount(),
            'restricted' => false,
            'games' => $games,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMember(TournamentRegistration $reg, int $cost, bool $isCaptain): array
    {
        $user = $reg->getUser();
        $avatar = $user?->getAvatar();
        $discordId = $user?->getDiscordId() ?? '';
        $avatarUrl = null;
        if ($avatar !== null && $avatar !== '' && $discordId !== '' && !str_starts_with($discordId, 'dev_bot_')) {
            $avatarUrl = sprintf('https://cdn.discordapp.com/avatars/%s/%s.png?size=64', $discordId, $avatar);
        }

        return [
            'registrationId' => $reg->getId(),
            'userId' => $user?->getId(),
            'username' => $user?->getUsername() ?? '',
            'riotId' => $reg->getRiotId(),
            'region' => $reg->getRegion(),
            'lolRank' => $reg->getLolRank(),
            'tierSlug' => $this->rankResolver->getTierSlug($reg->getLolRank()),
            'tierOrder' => $this->rankResolver->getTierOrder($reg->getLolRank()),
            'avatarUrl' => $avatarUrl,
            'cost' => $cost,
            'isCaptain' => $isCaptain,
        ];
    }
}
