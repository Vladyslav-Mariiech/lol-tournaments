<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentBracket;
use App\Entity\TournamentMatch;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserAchievement;
use Doctrine\ORM\EntityManagerInterface;

final class AchievementService
{
    public const CODE_TOURNAMENT_CHAMPION = 'TOURNAMENT_CHAMPION';
    public const CODE_TOURNAMENT_FINALIST = 'TOURNAMENT_FINALIST';
    public const CODE_UNDEFEATED_RUN = 'UNDEFEATED_RUN';
    public const CODE_DRAFT_CAPTAIN = 'DRAFT_CAPTAIN';
    public const CODE_FIRST_OVERALL_PICK = 'FIRST_OVERALL_PICK';
    public const CODE_ARENA_VETERAN = 'ARENA_VETERAN';

    private const DISPLAY_ORDER = [
        self::CODE_TOURNAMENT_CHAMPION,
        self::CODE_UNDEFEATED_RUN,
        self::CODE_TOURNAMENT_FINALIST,
        self::CODE_FIRST_OVERALL_PICK,
        self::CODE_DRAFT_CAPTAIN,
        self::CODE_ARENA_VETERAN,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function onDraftInitialized(Tournament $tournament): void
    {
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(['tournament' => $tournament]);
        foreach ($teams as $team) {
            $captainUser = $team->getCaptain()?->getUser();
            if ($captainUser !== null) {
                $this->unlockForTournament($captainUser, self::CODE_DRAFT_CAPTAIN, $tournament);
            }
        }

        $registrations = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        foreach ($registrations as $reg) {
            $u = $reg->getUser();
            if ($u !== null) {
                $this->syncVeteranMilestone($u, true);
            }
        }
    }

    public function onDraftPickMade(Tournament $tournament, DraftPick $pick): void
    {
        if ($pick->getPickNumber() !== 1) {
            return;
        }

        $user = $pick->getRegistration()?->getUser();
        if ($user !== null) {
            $this->unlockForTournament($user, self::CODE_FIRST_OVERALL_PICK, $tournament);
        }
    }

    /**
     * @param list<TournamentMatch> $allMatches
     */
    public function onBracketCompleted(
        Tournament $tournament,
        TournamentBracket $bracket,
        array $allMatches,
    ): void {
        if ($bracket->getStatus() !== 'completed') {
            return;
        }

        $championTeam = $bracket->getChampionTeam();
        if ($championTeam === null) {
            return;
        }

        $championUsers = $this->collectTeamUsers($tournament, $championTeam);
        foreach ($championUsers as $user) {
            $this->unlockForTournament($user, self::CODE_TOURNAMENT_CHAMPION, $tournament);
            $this->unlockForTournament($user, self::CODE_TOURNAMENT_FINALIST, $tournament);
        }

        $runnerUpTeam = $bracket->getRunnerUpTeam();
        if ($runnerUpTeam !== null) {
            foreach ($this->collectTeamUsers($tournament, $runnerUpTeam) as $user) {
                $this->unlockForTournament($user, self::CODE_TOURNAMENT_FINALIST, $tournament);
            }
        }

        $champTeamId = $championTeam->getId();
        if ($champTeamId !== null) {
            $playedCount = 0;
            $lostCount = 0;
            foreach ($allMatches as $match) {
                if ($match->isBye() || $match->getStatus() !== 'completed') {
                    continue;
                }
                $inMatch = ($match->getTeamA()?->getId() === $champTeamId)
                    || ($match->getTeamB()?->getId() === $champTeamId);
                if (!$inMatch) {
                    continue;
                }
                $playedCount++;
                if ($match->getWinner()?->getId() !== $champTeamId) {
                    $lostCount++;
                }
            }

            if ($playedCount > 0 && $lostCount === 0) {
                foreach ($championUsers as $user) {
                    $this->unlockForTournament($user, self::CODE_UNDEFEATED_RUN, $tournament);
                }
            }
        }

        $registrations = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        foreach ($registrations as $reg) {
            $u = $reg->getUser();
            if ($u !== null) {
                $this->syncVeteranMilestone($u, true);
            }
        }
    }

    public function syncVeteranMilestone(User $user, bool $includeCurrentPending = false): bool
    {
        if ($this->isBotUser($user)) {
            return false;
        }

        $count = $this->em->getRepository(TournamentRegistration::class)->count(['user' => $user]);
        if ($count < 1 && !$includeCurrentPending) {
            return false;
        }
        $effectiveCount = max(1, $count);

        $tier = match (true) {
            $effectiveCount >= 10 => 'master',
            $effectiveCount >= 5 => 'gold',
            $effectiveCount >= 3 => 'silver',
            default => 'bronze',
        };

        $existing = $this->findAchievement($user, self::CODE_ARENA_VETERAN, null);
        if ($existing === null) {
            $ach = new UserAchievement();
            $ach->setUser($user);
            $ach->setCode(self::CODE_ARENA_VETERAN);
            $ach->setTournamentId(null);
            $ach->setTournamentName(null);
            $ach->setMeta([
                'tournamentsCount' => $effectiveCount,
                'tier' => $tier,
            ]);
            $this->em->persist($ach);
            return true;
        }

        $meta = $existing->getMeta() ?? [];
        if (($meta['tournamentsCount'] ?? 0) !== $effectiveCount || ($meta['tier'] ?? '') !== $tier) {
            $existing->setMeta([
                'tournamentsCount' => $effectiveCount,
                'tier' => $tier,
            ]);
            return true;
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserAchievementsSummary(User $user): array
    {
        if ($this->syncVeteranMilestone($user, false)) {
            $this->em->flush();
        }

        $rows = $this->em->getRepository(UserAchievement::class)->findBy(
            ['user' => $user],
            ['unlockedAt' => 'DESC', 'id' => 'DESC'],
        );

        /** @var array<string, list<UserAchievement>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->getCode()][] = $row;
        }

        $result = [];
        foreach (self::DISPLAY_ORDER as $code) {
            if (!isset($grouped[$code])) {
                continue;
            }
            $items = $grouped[$code];
            $latest = $items[0];
            $meta = $latest->getMeta() ?? [];

            $result[] = [
                'code' => $code,
                'count' => $code === self::CODE_ARENA_VETERAN
                    ? (int) ($meta['tournamentsCount'] ?? count($items))
                    : count($items),
                'tier' => isset($meta['tier']) ? (string) $meta['tier'] : null,
                'latestUnlockedAt' => $latest->getUnlockedAt()->format(\DateTimeInterface::ATOM),
                'entries' => array_values(array_map(static fn (UserAchievement $a): array => [
                    'tournamentId' => $a->getTournamentId(),
                    'tournamentName' => $a->getTournamentName(),
                    'unlockedAt' => $a->getUnlockedAt()->format(\DateTimeInterface::ATOM),
                ], $items)),
            ];
        }

        return $result;
    }

    private function unlockForTournament(User $user, string $code, Tournament $tournament): void
    {
        if ($this->isBotUser($user)) {
            return;
        }

        $tournamentId = $tournament->getId();
        if ($this->findAchievement($user, $code, $tournamentId) !== null) {
            return;
        }

        $ach = new UserAchievement();
        $ach->setUser($user);
        $ach->setCode($code);
        $ach->setTournamentId($tournamentId);
        $ach->setTournamentName($tournament->getName());
        $this->em->persist($ach);
    }

    private function findAchievement(User $user, string $code, ?int $tournamentId): ?UserAchievement
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if (
                $pending instanceof UserAchievement
                && $pending->getUser()?->getId() === $user->getId()
                && $pending->getCode() === $code
                && $pending->getTournamentId() === $tournamentId
            ) {
                return $pending;
            }
        }

        return $this->em->getRepository(UserAchievement::class)->findOneBy([
            'user' => $user,
            'code' => $code,
            'tournamentId' => $tournamentId,
        ]);
    }

    /**
     * @return list<User>
     */
    private function collectTeamUsers(Tournament $tournament, DraftTeam $team): array
    {
        $usersById = [];
        $capUser = $team->getCaptain()?->getUser();
        if ($capUser !== null && $capUser->getId() !== null) {
            $usersById[$capUser->getId()] = $capUser;
        }

        $picks = $this->em->getRepository(DraftPick::class)->findBy([
            'tournament' => $tournament,
            'team' => $team,
        ]);
        foreach ($picks as $pick) {
            $u = $pick->getRegistration()?->getUser();
            if ($u !== null && $u->getId() !== null) {
                $usersById[$u->getId()] = $u;
            }
        }

        return array_values($usersById);
    }

    private function isBotUser(User $user): bool
    {
        $discordId = $user->getDiscordId() ?? '';
        return $discordId !== '' && str_starts_with($discordId, 'dev_bot_');
    }
}
