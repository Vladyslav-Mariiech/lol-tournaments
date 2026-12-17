<?php

declare(strict_types=1);

namespace App\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\UserRiotLeagueAccount;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DraftStateBuilder
{
    private ?string $resolvedDdragonVersion = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RankTierResolver $rankResolver,
        private readonly DraftRoleResolver $roleResolver,
        private readonly CacheInterface $cache,
        private readonly HttpClientInterface $httpClient,
    ) {}

    public function build(Tournament $tournament): array
    {
        $registrations = $this->em->getRepository(TournamentRegistration::class)->findBy(
            ['tournament' => $tournament],
            ['id' => 'ASC']
        );

        /** @var DraftTeam[] $teams */
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC']
        );

        /** @var DraftPick[] $picks */
        $picks = $this->em->getRepository(DraftPick::class)->findBy(
            ['tournament' => $tournament],
            ['pickNumber' => 'ASC']
        );

        $checkinActive = $tournament->getStatus() !== 'registration';
        $confirmedCount = 0;
        $standbyCount = 0;
        $pendingCount = 0;

        foreach ($registrations as $r) {
            if ($r->getCheckinStatus() === 'confirmed') {
                $confirmedCount++;
                $checkinActive = true;
            } elseif ($r->getCheckinStatus() === 'standby') {
                $standbyCount++;
                $checkinActive = true;
            } else {
                $pendingCount++;
            }
        }

        $eligibleRegistrations = $checkinActive
            ? array_values(array_filter($registrations, static fn (TournamentRegistration $r): bool => $r->getCheckinStatus() === 'confirmed'))
            : $registrations;

        $standbyRegistrations = $checkinActive
            ? array_values(array_filter($registrations, static fn (TournamentRegistration $r): bool => $r->getCheckinStatus() !== 'confirmed'))
            : [];

        $willingCaptainsCount = count(array_filter(
            $eligibleRegistrations,
            static fn (TournamentRegistration $r): bool => $r->isCaptainWilling()
        ));

        $rankCosts = array_merge(RankTierResolver::DEFAULT_RANK_COSTS, $tournament->getRankCosts() ?? []);
        $lobbyPhase = $tournament->getDraftLobbyPhase();
        $rollDeadline = $tournament->getRollDeadline()?->format(\DateTimeInterface::ATOM);

        $formatLobbyItem = function (TournamentRegistration $reg) use ($tournament): array {
            $snapshot = $this->formatPlayer($reg);
            $discordId = $reg->getUser()?->getDiscordId() ?? '';
            return [
                ...$snapshot,
                'id' => $reg->getId(),
                'discordId' => $discordId,
                'cost' => $this->rankResolver->getRegistrationCost($tournament, $reg),
                'canAfford' => true,
                'isCaptainWilling' => $reg->isCaptainWilling(),
                'checkinStatus' => $reg->getCheckinStatus(),
                'isBot' => str_starts_with($discordId, 'dev_bot_'),
            ];
        };

        $standbyPool = array_map($formatLobbyItem, $standbyRegistrations);
        usort($standbyPool, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);

        if ($teams === []) {
            $lobbyPool = array_map($formatLobbyItem, $eligibleRegistrations);
            usort($lobbyPool, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);

            return [
                'initialized' => false,
                'lobbyPhase' => 'assigning_captains',
                'rollDeadline' => null,
                'tournament' => [
                    'id' => $tournament->getId(),
                    'name' => $tournament->getName(),
                    'status' => $tournament->getStatus(),
                    'draftLobbyPhase' => 'assigning_captains',
                    'draftMode' => $tournament->getDraftMode(),
                    'teamBudget' => $tournament->getTeamBudget() ?? 30,
                    'rankCosts' => $rankCosts,
                ],
                'poolStats' => [
                    'totalRegistrations' => count($registrations),
                    'eligiblePlayers' => count($eligibleRegistrations),
                    'confirmedCount' => $confirmedCount,
                    'standbyCount' => $standbyCount,
                    'pendingCount' => $pendingCount,
                    'checkinActive' => $checkinActive,
                    'willingCaptains' => $willingCaptainsCount,
                ],
                'teams' => [],
                'picks' => [],
                'currentPick' => null,
                'pool' => $lobbyPool,
                'standbyPool' => $standbyPool,
            ];
        }

        $captainRegIds = [];
        $picksByTeam = [];
        $pickedRegIds = [];
        $currentPickObj = null;

        foreach ($teams as $t) {
            $captainRegIds[$t->getCaptain()->getId()] = true;
            $picksByTeam[$t->getId()] = [];
        }

        foreach ($picks as $p) {
            if ($p->getRegistration() !== null) {
                $pickedRegIds[$p->getRegistration()->getId()] = true;
                $picksByTeam[$p->getTeam()->getId()][] = $p;
            } elseif ($currentPickObj === null) {
                $currentPickObj = $p;
            }
        }

        $pool = [];
        foreach ($eligibleRegistrations as $reg) {
            $regId = $reg->getId();
            if (isset($captainRegIds[$regId]) || isset($pickedRegIds[$regId])) {
                continue;
            }

            $snapshot = $this->formatPlayer($reg);
            $pool[] = [
                ...$snapshot,
                'id' => $regId,
                'discordId' => $reg->getUser()?->getDiscordId() ?? '',
                'checkinStatus' => $reg->getCheckinStatus(),
                'cost' => $this->rankResolver->getRegistrationCost($tournament, $reg),
                'canAfford' => true,
            ];
        }

        $isBudgetMode = $tournament->getDraftMode() === 'budget';
        $teamBudget = $tournament->getTeamBudget() ?? 30;
        $teamsData = [];
        $teamRemainingMap = [];
        $teamOpenSlotsMap = [];

        foreach ($teams as $t) {
            $teamPicks = $picksByTeam[$t->getId()] ?? [];
            $picksCost = array_sum(array_map(static fn (DraftPick $p): int => $p->getCost(), $teamPicks));
            $totalSpent = $t->getCaptainCost() + $picksCost;
            $remaining = $isBudgetMode ? ($teamBudget - $totalSpent) : null;
            $openSlots = 4 - count($teamPicks);

            $teamRemainingMap[$t->getId()] = $remaining;
            $teamOpenSlotsMap[$t->getId()] = $openSlots;

            $capReg = $t->getCaptain();
            $capSnapshot = $this->formatPlayer($capReg);
            $resolvedRoles = $this->roleResolver->ensureTeamRoles($t, $teamPicks);
            $pickRolesMap = $resolvedRoles['pickRoles'];

            $teamsData[] = [
                'id' => $t->getId(),
                'name' => $t->getName(),
                'seedOrder' => $t->getSeedOrder(),
                'rollValue' => $t->getRollValue(),
                'tieGroup' => $t->getTieGroup(),
                'isReady' => $t->isReady(),
                'captainCost' => $t->getCaptainCost(),
                'picksCost' => $picksCost,
                'totalSpent' => $totalSpent,
                'remainingBudget' => $remaining,
                'captain' => [
                    ...$capSnapshot,
                    'registrationId' => $capReg->getId(),
                    'cost' => $t->getCaptainCost(),
                    'assignedRole' => $resolvedRoles['captainRole'],
                ],
                'roster' => array_map(function (DraftPick $p) use ($pickRolesMap): array {
                    $reg = $p->getRegistration();
                    $snapshot = $reg ? $this->formatPlayer($reg) : [];

                    return [
                        ...$snapshot,
                        'pickNumber' => $p->getPickNumber(),
                        'roundNumber' => $p->getRoundNumber(),
                        'registrationId' => $reg?->getId(),
                        'cost' => $p->getCost(),
                        'assignedRole' => $pickRolesMap[$p->getId()] ?? $p->getAssignedRole() ?? 'top',
                    ];
                }, $teamPicks),
            ];
        }

        if ($isBudgetMode && $currentPickObj !== null) {
            $activeTeamId = $currentPickObj->getTeam()->getId();
            $remBudget = $teamRemainingMap[$activeTeamId] ?? 0;
            $slotsAfterPick = max(0, ($teamOpenSlotsMap[$activeTeamId] ?? 1) - 1);

            foreach ($pool as $idx => $candidate) {
                $otherCosts = [];
                foreach ($pool as $otherIdx => $other) {
                    if ($otherIdx !== $idx) {
                        $otherCosts[] = $other['cost'];
                    }
                }
                sort($otherCosts);
                $minReserve = array_sum(array_slice($otherCosts, 0, $slotsAfterPick));

                $pool[$idx]['canAfford'] = ($candidate['cost'] + $minReserve) <= $remBudget;
            }
        }

        usort($pool, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);

        $picksTimeline = array_map(function (DraftPick $p): array {
            $reg = $p->getRegistration();
            $pickedData = null;

            if ($reg !== null) {
                $snapshot = $this->formatPlayer($reg);
                $pickedData = [
                    ...$snapshot,
                    'registrationId' => $reg->getId(),
                    'cost' => $p->getCost(),
                ];
            }

            return [
                'id' => $p->getId(),
                'pickNumber' => $p->getPickNumber(),
                'roundNumber' => $p->getRoundNumber(),
                'teamId' => $p->getTeam()->getId(),
                'teamName' => $p->getTeam()->getName(),
                'seedOrder' => $p->getTeam()->getSeedOrder(),
                'pickedPlayer' => $pickedData,
            ];
        }, $picks);

        $hasUnresolvedTies = false;
        $pendingRollCount = 0;
        $readyCount = 0;
        foreach ($teams as $t) {
            if ($t->getTieGroup() !== null) {
                $hasUnresolvedTies = true;
                if ($t->getRollValue() === null) {
                    $pendingRollCount++;
                }
            }
            if ($t->isReady()) {
                $readyCount++;
            }
        }

        $effectivePhase = ($picks !== [] && $lobbyPhase !== 'live') ? 'live' : $lobbyPhase;

        return [
            'initialized' => true,
            'lobbyPhase' => $effectivePhase,
            'rollDeadline' => $rollDeadline,
            'lobbySummary' => [
                'phase' => $effectivePhase,
                'hasUnresolvedTies' => $hasUnresolvedTies,
                'pendingRollCount' => $pendingRollCount,
                'readyCount' => $readyCount,
                'totalTeams' => count($teams),
                'allReady' => count($teams) > 0 && $readyCount === count($teams),
            ],
            'tournament' => [
                'id' => $tournament->getId(),
                'name' => $tournament->getName(),
                'format' => $tournament->getFormat() ?? '5v5',
                'status' => $tournament->getStatus(),
                'draftLobbyPhase' => $effectivePhase,
                'maxTeams' => $tournament->getMaxTeams() ?? 4,
                'bannerUrl' => $tournament->getBannerUrl(),
                'draftMode' => $tournament->getDraftMode(),
                'teamBudget' => $teamBudget,
                'rankCosts' => $rankCosts,
            ],
            'teams' => $teamsData,
            'picks' => $picksTimeline,
            'currentPick' => $currentPickObj ? [
                'id' => $currentPickObj->getId(),
                'pickNumber' => $currentPickObj->getPickNumber(),
                'roundNumber' => $currentPickObj->getRoundNumber(),
                'teamId' => $currentPickObj->getTeam()->getId(),
                'teamName' => $currentPickObj->getTeam()->getName(),
                'captainUserId' => $currentPickObj->getTeam()->getCaptain()->getUser()?->getId(),
            ] : null,
            'pool' => $pool,
            'standbyPool' => $standbyPool,
        ];
    }

    private function formatPlayer(TournamentRegistration $reg): array
    {
        $user = $reg->getUser();
        $discordId = $user?->getDiscordId() ?? '';
        $targetAcc = $this->resolveTargetRiotAccount($reg);
        $riotId = $reg->getRiotId() ?? $targetAcc?->getRiotId() ?? $user?->getUsername() ?? 'Unknown';
        $lolRank = $reg->getLolRank() ?? 'Unranked';
        $ddragonVersion = $this->getDdragonVersion();

        return [
            'userId' => $user?->getId(),
            'username' => $riotId,
            'riotId' => $riotId,
            'region' => $reg->getRegion() ?? $targetAcc?->getRegion() ?? 'EUW',
            'avatar' => $user?->getAvatar(),
            'avatarUrl' => $user?->resolveDraftAvatarUrl($targetAcc, $ddragonVersion),
            'profileBackground' => $user?->getProfileBackground(),
            'draftCardSkin' => $user?->getDraftCardSkin(),
            'isBot' => str_starts_with($discordId, 'dev_bot_'),
            'lolRank' => $lolRank,
            'tier' => $this->rankResolver->extractTier($lolRank),
            'tierSlug' => $this->rankResolver->getTierSlug($lolRank),
            'tierOrder' => $this->rankResolver->getTierOrder($lolRank),
            'secondaryAccounts' => $reg->getSecondaryAccounts(),
            'championTierList' => $user?->getChampionTierList() ?? [],
            'stats' => $this->resolveAccountStats($targetAcc),
            'links' => [
                'opgg' => $reg->getOpggUrl(),
                'leagueOfGraphs' => $reg->getLeagueofgraphsUrl(),
                'dpm' => $reg->getDpmUrl(),
            ],
        ];
    }

    private function resolveTargetRiotAccount(TournamentRegistration $reg): ?UserRiotLeagueAccount
    {
        $user = $reg->getUser();
        $targetAcc = $user?->getPrimaryRiotLeagueAccount();
        $regRiotId = $reg->getRiotId();

        if ($regRiotId !== null && $user !== null) {
            foreach ($user->getRiotLeagueAccounts() as $acc) {
                if (!$acc->isUnlinked() && strcasecmp($acc->getRiotId(), $regRiotId) === 0) {
                    return $acc;
                }
            }
        }

        return $targetAcc;
    }

    private function resolveAccountStats(?UserRiotLeagueAccount $targetAcc): ?array
    {
        $rawStats = $targetAcc?->getStatsJson();
        $stats = is_string($rawStats) ? json_decode($rawStats, true) : $rawStats;
        if (!is_array($stats)) {
            return null;
        }

        unset($stats['cachedMatches']);

        return $stats;
    }

    private function getDdragonVersion(): string
    {
        if ($this->resolvedDdragonVersion !== null) {
            return $this->resolvedDdragonVersion;
        }

        try {
            $this->resolvedDdragonVersion = $this->cache->get('ddragon.latest_version', function (ItemInterface $item): string {
                $item->expiresAfter(86400);
                $response = $this->httpClient->request('GET', 'https://ddragon.leagueoflegends.com/api/versions.json', [
                    'timeout' => 3.0,
                ]);
                $versions = $response->toArray(false);
                if (is_array($versions) && isset($versions[0]) && is_string($versions[0]) && $versions[0] !== '') {
                    return $versions[0];
                }

                return '15.24.1';
            });
        } catch (\Throwable) {
            $this->resolvedDdragonVersion = '15.24.1';
        }

        return $this->resolvedDdragonVersion;
    }
}
