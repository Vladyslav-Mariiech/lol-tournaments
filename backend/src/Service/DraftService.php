<?php

namespace App\Service;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use Doctrine\ORM\EntityManagerInterface;

class DraftService
{
    public const DEFAULT_RANK_COSTS = [
        'Challenger' => 18,
        'Grandmaster' => 14,
        'Master' => 9,
        'Diamond' => 7,
        'Emerald' => 3,
        'Platinum' => 2,
        'Gold' => 1,
        'Silver' => 1,
        'Bronze' => 1,
        'Iron' => 1,
        'Unranked' => 1,
    ];

    private const TIER_ORDER = [
        'Unranked' => 0,
        'Iron' => 1,
        'Bronze' => 2,
        'Silver' => 3,
        'Gold' => 4,
        'Platinum' => 5,
        'Emerald' => 6,
        'Diamond' => 7,
        'Master' => 8,
        'Grandmaster' => 9,
        'Challenger' => 10,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function extractTier(?string $lolRank): string
    {
        if (!$lolRank) {
            return 'Unranked';
        }
        $firstWord = explode(' ', trim($lolRank))[0] ?? 'Unranked';
        return isset(self::TIER_ORDER[$firstWord]) ? $firstWord : 'Unranked';
    }

    public function getRankCost(Tournament $tournament, ?string $lolRank): int
    {
        if ($tournament->getDraftMode() === 'free') {
            return 0;
        }
        $tier = $this->extractTier($lolRank);
        $costs = array_merge(self::DEFAULT_RANK_COSTS, $tournament->getRankCosts() ?? []);
        return max(0, (int) ($costs[$tier] ?? 1));
    }

    /**
     * Инициализация драфта: посев капитанов, roll при равных рангах и генерация 4 раундов Split Snake.
     */
    public function initializeDraft(
        Tournament $tournament,
        int $teamCount,
        string $draftMode = 'budget',
        int $teamBudget = 30,
        ?array $customRankCosts = null,
    ): void {
        if (!in_array($teamCount, [4, 8, 12, 16], true)) {
            throw new \InvalidArgumentException('Количество команд должно быть 4, 8, 12 или 16.');
        }

        $registrations = $this->em->getRepository(TournamentRegistration::class)->findBy(
            ['tournament' => $tournament],
            ['id' => 'ASC']
        );

        $requiredPlayers = $teamCount * 5;
        if (count($registrations) < $requiredPlayers) {
            throw new \RuntimeException(sprintf(
                'Недостаточно участников: нужно минимум %d (сейчас %d).',
                $requiredPlayers,
                count($registrations)
            ));
        }

        $willingCaptains = array_values(array_filter(
            $registrations,
            static fn (TournamentRegistration $r): bool => $r->isCaptainWilling()
        ));

        if (count($willingCaptains) < $teamCount) {
            throw new \RuntimeException(sprintf(
                'Недостаточно капитанов: нужно %d, готовы быть капитанами %d.',
                $teamCount,
                count($willingCaptains)
            ));
        }

        // Очищаем старый драфт, если был
        $this->resetDraft($tournament);

        $tournament->setDraftMode($draftMode);
        $tournament->setTeamBudget($draftMode === 'budget' ? max(4, $teamBudget) : null);
        if ($customRankCosts !== null) {
            $tournament->setRankCosts(array_merge(self::DEFAULT_RANK_COSTS, $customRankCosts));
        }

        // Берём N капитанов и группируем по лиге
        $selectedCaptains = array_slice($willingCaptains, 0, $teamCount);
        $byTier = [];
        foreach ($selectedCaptains as $cap) {
            $tier = $this->extractTier($cap->getLolRank());
            $tierNum = self::TIER_ORDER[$tier] ?? 0;
            $byTier[$tierNum][] = $cap;
        }

        // Сортируем лиги от слабой к сильной (низкий рейтинг пикает первым)
        ksort($byTier);

        $orderedCaptains = [];
        foreach ($byTier as $group) {
            if (count($group) === 1) {
                $orderedCaptains[] = ['reg' => $group[0], 'roll' => null];
                continue;
            }

            // Бросаем уникальный roll 1..100 при одинаковом рейтинге; выше roll -> раньше пик
            $usedRolls = [];
            $rolledGroup = [];
            foreach ($group as $cap) {
                do {
                    $roll = random_int(1, 100);
                } while (in_array($roll, $usedRolls, true));
                $usedRolls[] = $roll;
                $rolledGroup[] = ['reg' => $cap, 'roll' => $roll];
            }

            usort($rolledGroup, static fn (array $a, array $b): int => $b['roll'] <=> $a['roll']);
            foreach ($rolledGroup as $item) {
                $orderedCaptains[] = $item;
            }
        }

        // Создаём команды
        $teams = [];
        foreach ($orderedCaptains as $idx => $item) {
            /** @var TournamentRegistration $capReg */
            $capReg = $item['reg'];
            $capName = $capReg->getUser()?->getUsername() ?? ('Captain #' . ($idx + 1));
            $shortName = explode('#', $capName)[0];

            $team = new DraftTeam();
            $team->setTournament($tournament);
            $team->setCaptain($capReg);
            $team->setName('Team ' . $shortName);
            $team->setSeedOrder($idx + 1);
            $team->setRollValue($item['roll']);
            $team->setCaptainCost($this->getRankCost($tournament, $capReg->getLolRank()));
            $this->em->persist($team);

            $teams[] = $team;
        }

        // Генерируем 4 раунда Split Snake (A = нижняя половина 1..N/2, B = верхняя N/2+1..N)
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
        $this->em->flush();
    }

    public function resetDraft(Tournament $tournament): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\DraftPick p WHERE p.tournament = :t')
            ->setParameter('t', $tournament)
            ->execute();

        $this->em->createQuery('DELETE FROM App\Entity\DraftTeam tm WHERE tm.tournament = :t')
            ->setParameter('t', $tournament)
            ->execute();

        $tournament->setStatus('registration');
        $this->em->flush();
    }

    public function makePick(Tournament $tournament, int $registrationId): DraftPick
    {
        $state = $this->buildState($tournament);
        $currentPickId = $state['currentPick']['id'] ?? null;

        if ($currentPickId === null) {
            throw new \RuntimeException('Драфт уже завершён.');
        }

        /** @var DraftPick|null $pick */
        $pick = $this->em->getRepository(DraftPick::class)->find($currentPickId);
        if (!$pick || $pick->getRegistration() !== null) {
            throw new \RuntimeException('Текущий слот пика недоступен.');
        }

        $availableMap = [];
        foreach ($state['pool'] as $item) {
            $availableMap[$item['id']] = $item;
        }

        if (!isset($availableMap[$registrationId])) {
            throw new \RuntimeException('Игрок уже выбран или является капитаном.');
        }

        if (!$availableMap[$registrationId]['canAfford']) {
            throw new \RuntimeException('Недостаточно бюджета команды с учётом оставшихся слотов.');
        }

        /** @var TournamentRegistration $reg */
        $reg = $this->em->getRepository(TournamentRegistration::class)->find($registrationId);
        $pick->setRegistration($reg);
        $pick->setCost($availableMap[$registrationId]['cost']);
        $pick->setPickedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        // Если это был последний пик — переводим турнир в статус active
        $remainingOpen = $this->em->getRepository(DraftPick::class)->count([
            'tournament' => $tournament,
            'registration' => null,
        ]);
        if ($remainingOpen <= 1) {
            $tournament->setStatus('active');
        }

        $this->em->flush();
        return $pick;
    }

    public function autoPick(Tournament $tournament, bool $completeAll = false): int
    {
        $made = 0;
        do {
            $state = $this->buildState($tournament);
            if ($state['currentPick'] === null) {
                break;
            }

            $affordable = array_values(array_filter(
                $state['pool'],
                static fn (array $p): bool => $p['canAfford']
            ));

            // Если бюджет строго не позволяет никого, берём самого дешёвого из пула как fallback
            $candidates = $affordable !== [] ? $affordable : $state['pool'];
            if ($candidates === []) {
                break;
            }

            // Выбираем самого сильного доступного игрока под текущий бюджет
            usort($candidates, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);
            $chosen = $candidates[0];

            $this->makePick($tournament, $chosen['id']);
            $made++;
        } while ($completeAll);

        return $made;
    }

    public function buildState(Tournament $tournament): array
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

        $willingCaptainsCount = count(array_filter(
            $registrations,
            static fn (TournamentRegistration $r): bool => $r->isCaptainWilling()
        ));

        $rankCosts = array_merge(self::DEFAULT_RANK_COSTS, $tournament->getRankCosts() ?? []);

        if ($teams === []) {
            return [
                'initialized' => false,
                'tournament' => [
                    'id' => $tournament->getId(),
                    'name' => $tournament->getName(),
                    'status' => $tournament->getStatus(),
                    'draftMode' => $tournament->getDraftMode(),
                    'teamBudget' => $tournament->getTeamBudget() ?? 30,
                    'rankCosts' => $rankCosts,
                ],
                'poolStats' => [
                    'totalRegistrations' => count($registrations),
                    'willingCaptains' => $willingCaptainsCount,
                ],
                'teams' => [],
                'picks' => [],
                'currentPick' => null,
                'pool' => [],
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

        // Формируем свободный пул игроков (исключаем капитанов и уже выбранных)
        $pool = [];
        foreach ($registrations as $reg) {
            $regId = $reg->getId();
            if (isset($captainRegIds[$regId]) || isset($pickedRegIds[$regId])) {
                continue;
            }
            $tier = $this->extractTier($reg->getLolRank());
            $pool[] = [
                'id' => $regId,
                'userId' => $reg->getUser()?->getId(),
                'username' => $reg->getUser()?->getUsername() ?? 'Unknown',
                'discordId' => $reg->getUser()?->getDiscordId() ?? '',
                'avatar' => $reg->getUser()?->getAvatar(),
                'lolRank' => $reg->getLolRank() ?? 'Unranked',
                'tier' => $tier,
                'tierOrder' => self::TIER_ORDER[$tier] ?? 0,
                'cost' => $this->getRankCost($tournament, $reg->getLolRank()),
                'canAfford' => true,
            ];
        }

        // Расчёт бюджетов команд (стоимость капитана включена сразу!)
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
            $teamsData[] = [
                'id' => $t->getId(),
                'name' => $t->getName(),
                'seedOrder' => $t->getSeedOrder(),
                'rollValue' => $t->getRollValue(),
                'captainCost' => $t->getCaptainCost(),
                'picksCost' => $picksCost,
                'totalSpent' => $totalSpent,
                'remainingBudget' => $remaining,
                'captain' => [
                    'registrationId' => $capReg->getId(),
                    'userId' => $capReg->getUser()?->getId(),
                    'username' => $capReg->getUser()?->getUsername() ?? 'Captain',
                    'avatar' => $capReg->getUser()?->getAvatar(),
                    'lolRank' => $capReg->getLolRank() ?? 'Unranked',
                    'cost' => $t->getCaptainCost(),
                ],
                'roster' => array_map(static fn (DraftPick $p): array => [
                    'pickNumber' => $p->getPickNumber(),
                    'roundNumber' => $p->getRoundNumber(),
                    'registrationId' => $p->getRegistration()?->getId(),
                    'userId' => $p->getRegistration()?->getUser()?->getId(),
                    'username' => $p->getRegistration()?->getUser()?->getUsername() ?? '',
                    'lolRank' => $p->getRegistration()?->getLolRank() ?? 'Unranked',
                    'cost' => $p->getCost(),
                ], $teamPicks),
            ];
        }

        // Проверяем доступность каждого игрока для текущей команды с защитой от софт-лока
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

        // Сортируем пул от сильных к слабым для удобного просмотра
        usort($pool, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);

        $picksTimeline = array_map(static fn (DraftPick $p): array => [
            'id' => $p->getId(),
            'pickNumber' => $p->getPickNumber(),
            'roundNumber' => $p->getRoundNumber(),
            'teamId' => $p->getTeam()->getId(),
            'teamName' => $p->getTeam()->getName(),
            'seedOrder' => $p->getTeam()->getSeedOrder(),
            'pickedPlayer' => $p->getRegistration() ? [
                'username' => $p->getRegistration()->getUser()?->getUsername(),
                'lolRank' => $p->getRegistration()->getLolRank(),
                'cost' => $p->getCost(),
            ] : null,
        ], $picks);

        return [
            'initialized' => true,
            'tournament' => [
                'id' => $tournament->getId(),
                'name' => $tournament->getName(),
                'status' => $tournament->getStatus(),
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
        ];
    }
}
