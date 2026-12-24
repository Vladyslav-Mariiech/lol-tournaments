<?php

declare(strict_types=1);

namespace App\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;

final class DraftInitializer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RankTierResolver $rankResolver,
        private readonly DraftRoleResolver $roleResolver,
    ) {}

    /**
     * @param list<int> $captainRegistrationIds
     */
    public function initialize(
        Tournament $tournament,
        int $teamCount,
        string $draftMode = 'budget',
        int $teamBudget = 30,
        ?array $customRankCosts = null,
        array $captainRegistrationIds = [],
        bool $autoLaunch = false,
    ): void {
        if (!in_array($teamCount, [4, 8, 12, 16], true)) {
            throw new \InvalidArgumentException('Количество команд должно быть 4, 8, 12 или 16.');
        }

        $allRegistrations = $this->em->getRepository(TournamentRegistration::class)->findBy(
            ['tournament' => $tournament],
            ['id' => 'ASC']
        );

        $registrations = $this->filterEligibleRegistrations($tournament, $allRegistrations);

        $requiredPlayers = $teamCount * 5;
        if (count($registrations) < $requiredPlayers) {
            throw new \RuntimeException(sprintf(
                'Недостаточно подтверждённых участников: нужно минимум %d (сейчас %d).',
                $requiredPlayers,
                count($registrations)
            ));
        }

        $eligibleById = [];
        foreach ($registrations as $reg) {
            if ($reg->getId() !== null) {
                $eligibleById[$reg->getId()] = $reg;
            }
        }

        /** @var TournamentRegistration[] $selectedCaptains */
        $selectedCaptains = [];
        $usedIds = [];

        foreach ($captainRegistrationIds as $capId) {
            $capId = (int) $capId;
            if (isset($eligibleById[$capId]) && !isset($usedIds[$capId])) {
                $selectedCaptains[] = $eligibleById[$capId];
                $usedIds[$capId] = true;
            }
        }

        if (count($selectedCaptains) < $teamCount) {
            foreach ($registrations as $reg) {
                $regId = $reg->getId();
                if ($regId === null || isset($usedIds[$regId])) {
                    continue;
                }
                if ($reg->isCaptainWilling()) {
                    $selectedCaptains[] = $reg;
                    $usedIds[$regId] = true;
                    if (count($selectedCaptains) === $teamCount) {
                        break;
                    }
                }
            }
        }

        if (count($selectedCaptains) < $teamCount) {
            throw new \RuntimeException(sprintf(
                'Недостаточно капитанов в подтверждённом пуле: нужно %d, доступно %d.',
                $teamCount,
                count($selectedCaptains)
            ));
        }

        $this->clearDraftTables($tournament);

        $tournament->setDraftMode($draftMode);
        $tournament->setTeamBudget($draftMode === 'budget' ? max(4, $teamBudget) : null);
        if ($customRankCosts !== null) {
            $tournament->setRankCosts(array_merge(RankTierResolver::DEFAULT_RANK_COSTS, $customRankCosts));
        }

        // Сравнение капитанов:
        // - в Free Draft сравниваем базовый тир (Diamond II == Diamond III -> оба 'Diamond' -> ролл)
        // - в Budget Draft сравниваем итоговую стоимость капитана (pts), затем базовый тир
        $scored = [];
        foreach ($selectedCaptains as $cap) {
            $baseTierOrder = $this->rankResolver->getTierOrder($cap->getLolRank());
            $cost = $this->rankResolver->getRegistrationCost($tournament, $cap);
            $primary = $draftMode === 'free' ? $baseTierOrder : $cost;
            $secondary = $draftMode === 'free' ? 0 : $baseTierOrder;

            $scored[] = [
                'reg' => $cap,
                'primary' => $primary,
                'secondary' => $secondary,
                'bucketKey' => $primary . ':' . $secondary,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            return ($a['primary'] <=> $b['primary'])
                ?: ($a['secondary'] <=> $b['secondary'])
                ?: (($a['reg']->getId() ?? 0) <=> ($b['reg']->getId() ?? 0));
        });

        $bucketCounts = [];
        foreach ($scored as $item) {
            $bucketCounts[$item['bucketKey']] = ($bucketCounts[$item['bucketKey']] ?? 0) + 1;
        }

        $bucketIndexMap = [];
        $nextTieNum = 1;
        $hasTies = false;

        foreach ($scored as $idx => $item) {
            /** @var TournamentRegistration $capReg */
            $capReg = $item['reg'];
            $bKey = $item['bucketKey'];
            $isTied = ($bucketCounts[$bKey] ?? 0) > 1;

            if ($isTied) {
                $hasTies = true;
                if (!isset($bucketIndexMap[$bKey])) {
                    $bucketIndexMap[$bKey] = 'tie_' . $nextTieNum++;
                }
            }

            $capName = $capReg->getRiotId()
                ?? $capReg->getUser()?->getPrimaryRiotLeagueAccount()?->getRiotId()
                ?? $capReg->getUser()?->getUsername()
                ?? ('Captain #' . ($idx + 1));
            $shortName = explode('#', $capName)[0];

            $team = new DraftTeam();
            $team->setTournament($tournament);
            $team->setCaptain($capReg);
            $team->setName('Team ' . $shortName);
            $team->setSeedOrder($idx + 1);
            $team->setRollValue(null);
            $team->setTieGroup($isTied ? $bucketIndexMap[$bKey] : null);
            $team->setIsReady(false);
            $team->setCaptainCost($this->rankResolver->getRegistrationCost($tournament, $capReg));
            $team->setCaptainRole($this->roleResolver->resolveBestOpenRole($capReg, []));
            $this->em->persist($team);
        }

        $tournament->setStatus('draft');

        if ($autoLaunch) {
            $this->em->flush();
            $this->launchLiveDraft($tournament, true);
            return;
        }

        $tournament->setDraftLobbyPhase('checking_ranks');
        $tournament->setRollDeadline(
            $hasTies ? (new \DateTime('now', new \DateTimeZone('UTC')))->modify('+45 seconds') : null
        );
        $this->em->flush();
    }

    public function advanceFromRankCheck(Tournament $tournament): void
    {
        if ($tournament->getDraftLobbyPhase() !== 'checking_ranks') {
            return;
        }

        /** @var DraftTeam[] $teams */
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC']
        );

        if ($teams === []) {
            throw new \RuntimeException('Сначала назначьте капитанов команд.');
        }

        $hasUnresolvedTies = false;
        foreach ($teams as $team) {
            if ($team->getTieGroup() !== null) {
                $hasUnresolvedTies = true;
                break;
            }
        }

        if ($hasUnresolvedTies) {
            $tournament->setDraftLobbyPhase('rolling_ties');
            if ($tournament->getRollDeadline() === null) {
                $tournament->setRollDeadline((new \DateTime('now', new \DateTimeZone('UTC')))->modify('+45 seconds'));
            }
        } else {
            $tournament->setDraftLobbyPhase('ready_check');
            $tournament->setRollDeadline(null);
        }

        $this->em->flush();
    }

    public function rollTieBreaker(
        Tournament $tournament,
        ?int $teamId = null,
        bool $rollAll = false,
        ?string $rerollGroup = null,
        bool $allowAdminOverride = false,
    ): void {
        /** @var DraftTeam[] $teams */
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC']
        );

        if ($teams === []) {
            throw new \RuntimeException('Команды ещё не сформированы.');
        }

        if ($rerollGroup !== null && $rerollGroup !== '') {
            if (!$allowAdminOverride) {
                throw new \RuntimeException('Переброс доступен только организатору турнира.');
            }
            $matched = 0;
            foreach ($teams as $t) {
                if ($t->getTieGroup() === $rerollGroup) {
                    $t->setRollValue(null);
                    $matched++;
                }
            }
            if ($matched > 0) {
                $tournament->setDraftLobbyPhase('rolling_ties');
                $tournament->setRollDeadline((new \DateTime('now', new \DateTimeZone('UTC')))->modify('+45 seconds'));
                $this->em->flush();
            }
            return;
        }

        $teamsByGroup = [];
        foreach ($teams as $t) {
            if ($t->getTieGroup() !== null) {
                $teamsByGroup[$t->getTieGroup()][] = $t;
            }
        }

        if ($rollAll) {
            foreach ($teamsByGroup as $groupTeams) {
                $usedRolls = [];
                foreach ($groupTeams as $gt) {
                    if ($gt->getRollValue() !== null) {
                        $usedRolls[] = $gt->getRollValue();
                    }
                }
                foreach ($groupTeams as $gt) {
                    if ($gt->getRollValue() === null) {
                        $roll = $this->generateUniqueRoll($usedRolls);
                        $usedRolls[] = $roll;
                        $gt->setRollValue($roll);
                    }
                }
            }
        } elseif ($teamId !== null) {
            $target = null;
            foreach ($teams as $t) {
                if ($t->getId() === $teamId) {
                    $target = $t;
                    break;
                }
            }
            if ($target === null) {
                throw new \RuntimeException('Команда не найдена.');
            }
            $group = $target->getTieGroup();
            if ($group === null) {
                throw new \RuntimeException('Для этой команды конфликт рейтинга не зафиксирован.');
            }
            if ($target->getRollValue() !== null && !$allowAdminOverride) {
                throw new \RuntimeException('Бросок уже выполнен.');
            }

            $usedRolls = [];
            foreach ($teamsByGroup[$group] ?? [] as $gt) {
                if ($gt->getId() !== $target->getId() && $gt->getRollValue() !== null) {
                    $usedRolls[] = $gt->getRollValue();
                }
            }
            $target->setRollValue($this->generateUniqueRoll($usedRolls));
        }

        foreach ($teamsByGroup as $groupTeams) {
            $allRolled = true;
            foreach ($groupTeams as $gt) {
                if ($gt->getRollValue() === null) {
                    $allRolled = false;
                    break;
                }
            }
            if ($allRolled) {
                foreach ($groupTeams as $gt) {
                    $gt->setTieGroup(null);
                }
            }
        }

        $draftMode = $tournament->getDraftMode();
        usort($teams, function (DraftTeam $a, DraftTeam $b) use ($draftMode): int {
            $capA = $a->getCaptain();
            $capB = $b->getCaptain();
            $tierA = $this->rankResolver->getTierOrder($capA?->getLolRank());
            $tierB = $this->rankResolver->getTierOrder($capB?->getLolRank());
            $primA = $draftMode === 'free' ? $tierA : $a->getCaptainCost();
            $primB = $draftMode === 'free' ? $tierB : $b->getCaptainCost();
            $secA = $draftMode === 'free' ? 0 : $tierA;
            $secB = $draftMode === 'free' ? 0 : $tierB;

            $cmp = ($primA <=> $primB) ?: ($secA <=> $secB);
            if ($cmp !== 0) {
                return $cmp;
            }

            $rollA = $a->getRollValue() ?? -1;
            $rollB = $b->getRollValue() ?? -1;
            if ($rollA !== $rollB) {
                return $rollB <=> $rollA;
            }

            return $a->getSeedOrder() <=> $b->getSeedOrder();
        });

        foreach ($teams as $idx => $t) {
            $t->setSeedOrder($idx + 1);
        }

        $anyTieLeft = false;
        foreach ($teams as $t) {
            if ($t->getTieGroup() !== null) {
                $anyTieLeft = true;
                break;
            }
        }

        if ($anyTieLeft) {
            $tournament->setDraftLobbyPhase('rolling_ties');
        } else {
            $tournament->setDraftLobbyPhase('ready_check');
            $tournament->setRollDeadline(null);
        }

        $this->em->flush();
    }

    public function setCaptainReady(Tournament $tournament, int $teamId, bool $isReady = true): void
    {
        /** @var DraftTeam|null $team */
        $team = $this->em->getRepository(DraftTeam::class)->find($teamId);
        if (!$team || $team->getTournament()?->getId() !== $tournament->getId()) {
            throw new \RuntimeException('Команда не найдена в этом турнире.');
        }

        if ($team->getTieGroup() !== null && $isReady) {
            throw new \RuntimeException('Сначала необходимо разрешить конфликт рейтинга роллом.');
        }

        $team->setIsReady($isReady);
        $this->em->flush();
    }

    /**
     * @param list<int> $orderedTeamIds
     */
    public function reorderSeeds(Tournament $tournament, array $orderedTeamIds): void
    {
        /** @var DraftTeam[] $teams */
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC']
        );

        if ($teams === []) {
            throw new \RuntimeException('Команды ещё не созданы.');
        }

        $byId = [];
        foreach ($teams as $t) {
            if ($t->getId() !== null) {
                $byId[$t->getId()] = $t;
            }
        }

        $ordered = [];
        $seen = [];
        foreach ($orderedTeamIds as $tid) {
            $tid = (int) $tid;
            if (isset($byId[$tid]) && !isset($seen[$tid])) {
                $ordered[] = $byId[$tid];
                $seen[$tid] = true;
            }
        }
        foreach ($teams as $t) {
            $tid = $t->getId();
            if ($tid !== null && !isset($seen[$tid])) {
                $ordered[] = $t;
                $seen[$tid] = true;
            }
        }

        foreach ($ordered as $idx => $t) {
            $t->setSeedOrder($idx + 1);
            $t->setTieGroup(null);
        }

        if (in_array($tournament->getDraftLobbyPhase(), ['checking_ranks', 'rolling_ties'], true)) {
            $tournament->setDraftLobbyPhase('ready_check');
            $tournament->setRollDeadline(null);
        }

        $this->em->flush();
    }

    public function launchLiveDraft(Tournament $tournament, bool $force = false): void
    {
        /** @var DraftTeam[] $teams */
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC']
        );

        if ($teams === []) {
            throw new \RuntimeException('Сначала назначьте капитанов команд.');
        }

        $hasTies = false;
        foreach ($teams as $t) {
            if ($t->getTieGroup() !== null) {
                $hasTies = true;
                break;
            }
        }

        if ($hasTies) {
            if (!$force) {
                throw new \RuntimeException('Есть неразрешённые конфликты рейтинга капитанов. Сначала завершите ролл.');
            }
            $this->rollTieBreaker($tournament, null, true, null, true);
            $teams = $this->em->getRepository(DraftTeam::class)->findBy(
                ['tournament' => $tournament],
                ['seedOrder' => 'ASC']
            );
        }

        $this->em->createQuery('DELETE FROM App\Entity\DraftPick p WHERE p.tournament = :t')
            ->setParameter('t', $tournament)
            ->execute();

        $teamCount = count($teams);
        $half = intdiv($teamCount, 2);
        $halfA = array_slice($teams, 0, $half);
        $halfB = array_slice($teams, $half);

        $rounds = [
            1 => [...$halfA, ...$halfB],
            2 => [...$halfB, ...$halfA],
            3 => [...array_reverse($halfA), ...array_reverse($halfB)],
            4 => [...array_reverse($halfB), ...array_reverse($halfA)],
        ];

        $pickNumber = 1;
        foreach ($rounds as $roundNum => $roundTeams) {
            foreach ($roundTeams as $team) {
                $pick = new DraftPick();
                $pick->setTournament($tournament);
                $pick->setTeam($team);
                $pick->setRoundNumber($roundNum);
                $pick->setPickNumber($pickNumber++);
                $this->em->persist($pick);
            }
        }

        $tournament->setStatus('draft');
        $tournament->setDraftLobbyPhase('live');
        $tournament->setRollDeadline(null);
        $this->em->flush();
    }

    public function reset(Tournament $tournament): void
    {
        $this->clearDraftTables($tournament);

        $regs = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        $usedCheckin = false;
        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() !== 'pending') {
                $usedCheckin = true;
                break;
            }
        }

        $tournament->setDraftLobbyPhase('assigning_captains');
        $tournament->setRollDeadline(null);
        $tournament->setStatus($usedCheckin ? 'closed' : 'registration');
        $this->em->flush();
    }

    private function clearDraftTables(Tournament $tournament): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\DraftPick p WHERE p.tournament = :t')
            ->setParameter('t', $tournament)
            ->execute();

        $this->em->createQuery('DELETE FROM App\Entity\DraftTeam tm WHERE tm.tournament = :t')
            ->setParameter('t', $tournament)
            ->execute();
    }

    /**
     * @param TournamentRegistration[] $allRegistrations
     * @return TournamentRegistration[]
     */
    private function filterEligibleRegistrations(Tournament $tournament, array $allRegistrations): array
    {
        $checkinActive = $tournament->getStatus() !== 'registration';
        if (!$checkinActive) {
            foreach ($allRegistrations as $reg) {
                if ($reg->getCheckinStatus() !== 'pending') {
                    $checkinActive = true;
                    break;
                }
            }
        }

        if (!$checkinActive) {
            return $allRegistrations;
        }

        return array_values(array_filter(
            $allRegistrations,
            static fn (TournamentRegistration $r): bool => $r->getCheckinStatus() === 'confirmed'
        ));
    }

    /**
     * @param int[] $usedRolls
     */
    private function generateUniqueRoll(array $usedRolls): int
    {
        $attempts = 0;
        do {
            $roll = random_int(1, 100);
            $attempts++;
        } while (in_array($roll, $usedRolls, true) && $attempts < 200);

        return $roll;
    }
}
