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
    ) {}

    public function initialize(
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

        $this->reset($tournament);

        $tournament->setDraftMode($draftMode);
        $tournament->setTeamBudget($draftMode === 'budget' ? max(4, $teamBudget) : null);
        if ($customRankCosts !== null) {
            $tournament->setRankCosts(array_merge(RankTierResolver::DEFAULT_RANK_COSTS, $customRankCosts));
        }

        $selectedCaptains = array_slice($willingCaptains, 0, $teamCount);
        $byTier = [];
        foreach ($selectedCaptains as $cap) {
            $tierOrder = $this->rankResolver->getTierOrder($cap->getLolRank());
            $byTier[$tierOrder][] = $cap;
        }

        ksort($byTier);

        $orderedCaptains = [];
        foreach ($byTier as $group) {
            if (count($group) === 1) {
                $orderedCaptains[] = ['reg' => $group[0], 'roll' => null];
                continue;
            }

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

        $teams = [];
        foreach ($orderedCaptains as $idx => $item) {
            /** @var TournamentRegistration $capReg */
            $capReg = $item['reg'];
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
            $team->setRollValue($item['roll']);
            $team->setCaptainCost($this->rankResolver->getRankCost($tournament, $capReg->getLolRank()));
            $this->em->persist($team);

            $teams[] = $team;
        }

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

    public function reset(Tournament $tournament): void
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
}
