<?php

declare(strict_types=1);

namespace App\Service\Bracket;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentBracket;
use App\Entity\TournamentMatch;
use App\Service\Achievement\AchievementService;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;

final class BracketGeneratorService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RankTierResolver $rankResolver,
        private readonly AchievementService $achievementService,
    ) {}

    public function getOrInitBracket(Tournament $tournament): ?TournamentBracket
    {
        $bracket = $this->em->getRepository(TournamentBracket::class)->findOneBy([
            'tournament' => $tournament,
        ]);

        if ($bracket !== null) {
            return $bracket;
        }

        $teams = $this->getDraftTeams($tournament);
        if (count($teams) < 2) {
            return null;
        }

        $orderedIds = $this->computeSeededTeamIds($tournament, $teams, 'roster_strength', []);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setFormat('single_elimination');
        $bracket->setThirdPlaceMatch(false);
        $bracket->setSeedingMode('roster_strength');
        $bracket->setSeedTeamIds($orderedIds);
        $bracket->setStatus('seeding');

        $this->em->persist($bracket);
        $this->em->flush();

        return $bracket;
    }

    /**
     * @param list<int> $manualTeamIds
     */
    public function updateSeedingConfig(
        Tournament $tournament,
        string $format,
        bool $thirdPlaceMatch,
        string $seedingMode,
        array $manualTeamIds = [],
    ): TournamentBracket {
        $teams = $this->getDraftTeams($tournament);
        if (count($teams) < 2) {
            throw new \RuntimeException('BRACKET_NOT_ENOUGH_TEAMS');
        }

        $bracket = $this->getOrInitBracket($tournament);
        if ($bracket === null) {
            throw new \RuntimeException('BRACKET_NOT_ENOUGH_TEAMS');
        }

        if ($bracket->getStatus() !== 'seeding') {
            throw new \RuntimeException('BRACKET_ALREADY_GENERATED');
        }

        $validFormats = ['single_elimination', 'double_elimination'];
        if (!in_array($format, $validFormats, true)) {
            $format = 'single_elimination';
        }

        if ($format === 'double_elimination' && count($teams) < 3) {
            throw new \RuntimeException('DOUBLE_ELIM_MIN_3_TEAMS');
        }

        $validModes = ['roster_strength', 'draft_order', 'random', 'manual'];
        if (!in_array($seedingMode, $validModes, true)) {
            $seedingMode = 'roster_strength';
        }

        $orderedIds = $this->computeSeededTeamIds(
            $tournament,
            $teams,
            $seedingMode,
            $manualTeamIds !== [] ? $manualTeamIds : $bracket->getSeedTeamIds(),
        );

        $bracket->setFormat($format);
        $bracket->setThirdPlaceMatch($format === 'single_elimination' && $thirdPlaceMatch);
        $bracket->setSeedingMode($seedingMode);
        $bracket->setSeedTeamIds($orderedIds);
        $bracket->touch();

        $this->em->flush();

        return $bracket;
    }

    public function generateBracket(
        Tournament $tournament,
        int $defaultBestOf = 1,
        ?int $finalBestOf = null,
    ): TournamentBracket {
        $teams = $this->getDraftTeams($tournament);
        if (count($teams) < 2) {
            throw new \RuntimeException('BRACKET_NOT_ENOUGH_TEAMS');
        }

        $bracket = $this->getOrInitBracket($tournament);
        if ($bracket === null) {
            throw new \RuntimeException('BRACKET_NOT_ENOUGH_TEAMS');
        }

        if ($bracket->getFormat() === 'double_elimination' && count($teams) < 3) {
            throw new \RuntimeException('DOUBLE_ELIM_MIN_3_TEAMS');
        }

        $defaultBestOf = in_array($defaultBestOf, [1, 3, 5], true) ? $defaultBestOf : 1;
        $resolvedFinalBestOf = ($finalBestOf !== null && in_array($finalBestOf, [1, 3, 5], true))
            ? $finalBestOf
            : ($bracket->getFormat() === 'double_elimination' ? max(3, $defaultBestOf) : $defaultBestOf);

        $this->em->createQuery('DELETE FROM App\Entity\TournamentMatch m WHERE m.bracket = :b')
            ->setParameter('b', $bracket)
            ->execute();

        $teamById = [];
        foreach ($teams as $t) {
            $teamById[$t->getId()] = $t;
        }

        $orderedIds = $this->computeSeededTeamIds($tournament, $teams, 'manual', $bracket->getSeedTeamIds());
        $bracket->setSeedTeamIds($orderedIds);

        /** @var list<DraftTeam> $seededTeams */
        $seededTeams = [];
        foreach ($orderedIds as $tid) {
            if (isset($teamById[$tid])) {
                $seededTeams[] = $teamById[$tid];
            }
        }

        $n = count($seededTeams);
        $bracketSize = 2;
        while ($bracketSize < $n) {
            $bracketSize *= 2;
        }
        $winnersRounds = (int) log($bracketSize, 2);
        $seedOrder = self::buildStandardSeedOrder($bracketSize);

        /** @var list<TournamentMatch> $allMatches */
        $allMatches = [];
        $displayCounter = 1;

        /** @var array<int, list<TournamentMatch>> $wbMatches */
        $wbMatches = [];
        for ($r = 1; $r <= $winnersRounds; $r++) {
            $matchesInRound = (int) ($bracketSize / (2 ** $r));
            $wbMatches[$r] = [];
            for ($m = 1; $m <= $matchesInRound; $m++) {
                $match = new TournamentMatch();
                $match->setTournament($tournament);
                $match->setBracket($bracket);
                $match->setStage('winners');
                $match->setRoundNumber($r);
                $match->setMatchNumber($m);
                $match->setBestOf($defaultBestOf);
                $wbMatches[$r][] = $match;
                $allMatches[] = $match;
            }
        }

        for ($r = 1; $r < $winnersRounds; $r++) {
            foreach ($wbMatches[$r] as $idx => $match) {
                $nextIdx = intdiv($idx, 2);
                $slot = ($idx % 2 === 0) ? 'A' : 'B';
                $match->setNextWinnerMatch($wbMatches[$r + 1][$nextIdx]);
                $match->setNextWinnerSlot($slot);
            }
        }

        for ($idx = 0; $idx < count($wbMatches[1]); $idx++) {
            $match = $wbMatches[1][$idx];
            $seedA = $seedOrder[$idx * 2];
            $seedB = $seedOrder[$idx * 2 + 1];

            $teamA = $seedA <= $n ? $seededTeams[$seedA - 1] : null;
            $teamB = $seedB <= $n ? $seededTeams[$seedB - 1] : null;

            $match->setTeamA($teamA);
            $match->setSeedA($teamA ? $seedA : null);
            $match->setByeSlotA($teamA === null);

            $match->setTeamB($teamB);
            $match->setSeedB($teamB ? $seedB : null);
            $match->setByeSlotB($teamB === null);
        }

        if ($bracket->getFormat() === 'single_elimination') {
            $wbMatches[$winnersRounds][0]->setBestOf($resolvedFinalBestOf);

            if ($bracket->hasThirdPlaceMatch() && $winnersRounds >= 2) {
                $thirdMatch = new TournamentMatch();
                $thirdMatch->setTournament($tournament);
                $thirdMatch->setBracket($bracket);
                $thirdMatch->setStage('third_place');
                $thirdMatch->setRoundNumber(1);
                $thirdMatch->setMatchNumber(1);
                $thirdMatch->setBestOf($defaultBestOf);
                $allMatches[] = $thirdMatch;

                $semiRound = $winnersRounds - 1;
                $wbMatches[$semiRound][0]->setNextLoserMatch($thirdMatch);
                $wbMatches[$semiRound][0]->setNextLoserSlot('A');
                $wbMatches[$semiRound][1]->setNextLoserMatch($thirdMatch);
                $wbMatches[$semiRound][1]->setNextLoserSlot('B');
            }
        } else {
            $losersRoundsCount = max(1, ($winnersRounds - 1) * 2);
            /** @var array<int, list<TournamentMatch>> $lbMatches */
            $lbMatches = [];

            for ($lr = 1; $lr <= $losersRoundsCount; $lr++) {
                $k = intdiv($lr + 1, 2) + 1;
                $countInLbRound = max(1, (int) ($bracketSize / (2 ** $k)));
                $lbMatches[$lr] = [];
                for ($m = 1; $m <= $countInLbRound; $m++) {
                    $lm = new TournamentMatch();
                    $lm->setTournament($tournament);
                    $lm->setBracket($bracket);
                    $lm->setStage('losers');
                    $lm->setRoundNumber($lr);
                    $lm->setMatchNumber($m);
                    $lm->setBestOf($defaultBestOf);
                    $lbMatches[$lr][] = $lm;
                    $allMatches[] = $lm;
                }
            }

            for ($lr = 1; $lr < $losersRoundsCount; $lr++) {
                $isOddToEven = ($lr % 2 === 1);
                foreach ($lbMatches[$lr] as $idx => $lm) {
                    if ($isOddToEven) {
                        $lm->setNextWinnerMatch($lbMatches[$lr + 1][$idx]);
                        $lm->setNextWinnerSlot('A');
                    } else {
                        $nextIdx = intdiv($idx, 2);
                        $slot = ($idx % 2 === 0) ? 'A' : 'B';
                        $lm->setNextWinnerMatch($lbMatches[$lr + 1][$nextIdx]);
                        $lm->setNextWinnerSlot($slot);
                    }
                }
            }

            foreach ($wbMatches[1] as $idx => $wm) {
                $lbIdx = intdiv($idx, 2);
                $slot = ($idx % 2 === 0) ? 'A' : 'B';
                $wm->setNextLoserMatch($lbMatches[1][$lbIdx]);
                $wm->setNextLoserSlot($slot);
            }

            for ($r = 2; $r <= $winnersRounds; $r++) {
                $targetLbRound = 2 * $r - 2;
                $wmList = $wbMatches[$r];
                $totalWm = count($wmList);
                foreach ($wmList as $idx => $wm) {
                    $targetIdx = $totalWm - 1 - $idx;
                    $wm->setNextLoserMatch($lbMatches[$targetLbRound][$targetIdx]);
                    $wm->setNextLoserSlot('B');
                }
            }

            $grandFinal = new TournamentMatch();
            $grandFinal->setTournament($tournament);
            $grandFinal->setBracket($bracket);
            $grandFinal->setStage('grand_final');
            $grandFinal->setRoundNumber(1);
            $grandFinal->setMatchNumber(1);
            $grandFinal->setBestOf($resolvedFinalBestOf);
            $allMatches[] = $grandFinal;

            $wbFinal = $wbMatches[$winnersRounds][0];
            $wbFinal->setNextWinnerMatch($grandFinal);
            $wbFinal->setNextWinnerSlot('A');

            $lbFinal = $lbMatches[$losersRoundsCount][0];
            $lbFinal->setNextWinnerMatch($grandFinal);
            $lbFinal->setNextWinnerSlot('B');
        }

        foreach ($allMatches as $match) {
            $match->setDisplayOrder($displayCounter++);
            $this->em->persist($match);
        }

        $this->propagateByes($allMatches);

        $bracket->setStatus('active');
        $bracket->setChampionTeam(null);
        $bracket->setRunnerUpTeam(null);
        $bracket->setThirdPlaceTeam(null);
        $bracket->touch();

        $tournament->setStatus('active');
        $this->em->flush();

        return $bracket;
    }

    public function reportMatchScore(
        TournamentMatch $match,
        int $scoreA,
        int $scoreB,
        ?int $bestOf = null,
    ): TournamentBracket {
        if ($match->isBye()) {
            throw new \RuntimeException('MATCH_IS_BYE');
        }

        $teamA = $match->getTeamA();
        $teamB = $match->getTeamB();
        if ($teamA === null || $teamB === null) {
            throw new \RuntimeException('MATCH_TEAMS_NOT_READY');
        }

        if ($bestOf !== null && in_array($bestOf, [1, 3, 5], true)) {
            $match->setBestOf($bestOf);
        }

        $effectiveBestOf = $match->getBestOf();
        $winsNeeded = intdiv($effectiveBestOf, 2) + 1;

        if ($scoreA < 0 || $scoreB < 0 || $scoreA > $winsNeeded || $scoreB > $winsNeeded) {
            throw new \RuntimeException('MATCH_INVALID_SCORE');
        }
        if ($scoreA === $winsNeeded && $scoreB === $winsNeeded) {
            throw new \RuntimeException('MATCH_INVALID_SCORE');
        }

        $seriesFinished = ($scoreA === $winsNeeded || $scoreB === $winsNeeded);
        $winner = null;
        $winnerSeed = null;
        $loser = null;
        $loserSeed = null;

        if ($seriesFinished) {
            $winner = $scoreA === $winsNeeded ? $teamA : $teamB;
            $winnerSeed = $scoreA === $winsNeeded ? $match->getSeedA() : $match->getSeedB();
            $loser = $scoreA === $winsNeeded ? $teamB : $teamA;
            $loserSeed = $scoreA === $winsNeeded ? $match->getSeedB() : $match->getSeedA();
        }

        $previousWinner = $match->getWinner();
        if ($previousWinner !== null && ($winner === null || $previousWinner->getId() !== $winner->getId())) {
            $nextW = $match->getNextWinnerMatch();
            if ($nextW !== null && $nextW->getStatus() === 'completed' && !$nextW->isBye()) {
                throw new \RuntimeException('MATCH_DOWNSTREAM_ALREADY_COMPLETED');
            }
            $nextL = $match->getNextLoserMatch();
            if ($nextL !== null && $nextL->getStatus() === 'completed' && !$nextL->isBye()) {
                throw new \RuntimeException('MATCH_DOWNSTREAM_ALREADY_COMPLETED');
            }
        }

        $match->setScoreA($scoreA);
        $match->setScoreB($scoreB);

        if ($seriesFinished && $winner !== null && $loser !== null) {
            $match->setWinner($winner);
            $match->setStatus('completed');
            $match->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            if ($match->getNextWinnerMatch() !== null) {
                $this->placeTeamInSlot(
                    $match->getNextWinnerMatch(),
                    $match->getNextWinnerSlot() ?? 'A',
                    $winner,
                    $winnerSeed,
                );
            }

            if ($match->getNextLoserMatch() !== null) {
                $this->placeTeamInSlot(
                    $match->getNextLoserMatch(),
                    $match->getNextLoserSlot() ?? 'A',
                    $loser,
                    $loserSeed,
                );
            }
        } else {
            $match->setWinner(null);
            $match->setStatus('ready');
            $match->setCompletedAt(null);

            if ($previousWinner !== null) {
                if ($match->getNextWinnerMatch() !== null) {
                    $this->clearSlot($match->getNextWinnerMatch(), $match->getNextWinnerSlot() ?? 'A');
                }
                if ($match->getNextLoserMatch() !== null) {
                    $this->clearSlot($match->getNextLoserMatch(), $match->getNextLoserSlot() ?? 'A');
                }
            }
        }

        $bracket = $match->getBracket();
        $allMatches = $this->em->getRepository(TournamentMatch::class)->findBy(
            ['bracket' => $bracket],
            ['displayOrder' => 'ASC']
        );
        $this->propagateByes($allMatches);
        $this->evaluateBracketCompletion($bracket, $allMatches);

        $this->em->flush();

        return $bracket;
    }

    public function updateMatchBestOf(TournamentMatch $match, int $bestOf, bool $applyToRound = false): void
    {
        if (!in_array($bestOf, [1, 3, 5], true)) {
            throw new \RuntimeException('INVALID_BEST_OF');
        }

        if ($applyToRound) {
            $roundMatches = $this->em->getRepository(TournamentMatch::class)->findBy([
                'bracket' => $match->getBracket(),
                'stage' => $match->getStage(),
                'roundNumber' => $match->getRoundNumber(),
            ]);
            foreach ($roundMatches as $rm) {
                $rm->setBestOf($bestOf);
            }
        } else {
            $match->setBestOf($bestOf);
        }

        $match->getBracket()?->touch();
        $this->em->flush();
    }

    public function resetBracketToSeeding(Tournament $tournament): TournamentBracket
    {
        $bracket = $this->getOrInitBracket($tournament);
        if ($bracket === null) {
            throw new \RuntimeException('BRACKET_NOT_ENOUGH_TEAMS');
        }

        $this->em->createQuery('DELETE FROM App\Entity\TournamentMatch m WHERE m.bracket = :b')
            ->setParameter('b', $bracket)
            ->execute();

        $bracket->setStatus('seeding');
        $bracket->setChampionTeam(null);
        $bracket->setRunnerUpTeam(null);
        $bracket->setThirdPlaceTeam(null);
        $bracket->touch();

        $tournament->setStatus('draft');
        $this->em->flush();

        return $bracket;
    }

    /**
     * @return list<DraftTeam>
     */
    private function getDraftTeams(Tournament $tournament): array
    {
        return $this->em->getRepository(DraftTeam::class)->findBy(
            ['tournament' => $tournament],
            ['seedOrder' => 'ASC', 'id' => 'ASC']
        );
    }

    /**
     * @param list<DraftTeam> $teams
     * @param list<int> $preferredIds
     * @return list<int>
     */
    private function computeSeededTeamIds(
        Tournament $tournament,
        array $teams,
        string $mode,
        array $preferredIds,
    ): array {
        $validIds = array_map(static fn (DraftTeam $t): int => (int) $t->getId(), $teams);
        $validSet = array_flip($validIds);

        if ($mode === 'manual' && $preferredIds !== []) {
            $result = [];
            foreach ($preferredIds as $id) {
                if (isset($validSet[$id]) && !in_array($id, $result, true)) {
                    $result[] = $id;
                }
            }
            foreach ($validIds as $id) {
                if (!in_array($id, $result, true)) {
                    $result[] = $id;
                }
            }
            return $result;
        }

        if ($mode === 'random') {
            $shuffled = $validIds;
            shuffle($shuffled);
            return $shuffled;
        }

        if ($mode === 'draft_order') {
            usort($teams, static fn (DraftTeam $a, DraftTeam $b): int => $a->getSeedOrder() <=> $b->getSeedOrder());
            return array_map(static fn (DraftTeam $t): int => (int) $t->getId(), $teams);
        }

        $picks = $this->em->getRepository(DraftPick::class)->findBy(['tournament' => $tournament]);
        $picksByTeam = [];
        foreach ($picks as $pick) {
            if ($pick->getRegistration() !== null) {
                $picksByTeam[$pick->getTeam()->getId()][] = $pick;
            }
        }

        $strengthMap = [];
        foreach ($teams as $team) {
            $tid = (int) $team->getId();
            $teamPicks = $picksByTeam[$tid] ?? [];
            $totalCost = $team->getCaptainCost();
            $tierSum = $this->rankResolver->getTierOrder($team->getCaptain()?->getLolRank());

            foreach ($teamPicks as $p) {
                $totalCost += $p->getCost();
                $tierSum += $this->rankResolver->getTierOrder($p->getRegistration()?->getLolRank());
            }

            $strengthMap[$tid] = [$totalCost, $tierSum, -$team->getSeedOrder()];
        }

        usort($teams, static function (DraftTeam $a, DraftTeam $b) use ($strengthMap): int {
            $sa = $strengthMap[(int) $a->getId()] ?? [0, 0, 0];
            $sb = $strengthMap[(int) $b->getId()] ?? [0, 0, 0];
            return $sb <=> $sa;
        });

        return array_map(static fn (DraftTeam $t): int => (int) $t->getId(), $teams);
    }

    /**
     * @return list<int>
     */
    public static function buildStandardSeedOrder(int $bracketSize): array
    {
        $order = [1, 2];
        while (count($order) < $bracketSize) {
            $nextSum = count($order) * 2 + 1;
            $expanded = [];
            foreach ($order as $seed) {
                $expanded[] = $seed;
                $expanded[] = $nextSum - $seed;
            }
            $order = $expanded;
        }
        return $order;
    }

    private function placeTeamInSlot(
        TournamentMatch $targetMatch,
        string $slot,
        DraftTeam $team,
        ?int $seed,
    ): void {
        if ($slot === 'B') {
            $targetMatch->setTeamB($team);
            $targetMatch->setSeedB($seed);
            $targetMatch->setByeSlotB(false);
        } else {
            $targetMatch->setTeamA($team);
            $targetMatch->setSeedA($seed);
            $targetMatch->setByeSlotA(false);
        }

        if ($targetMatch->getTeamA() !== null && $targetMatch->getTeamB() !== null && $targetMatch->getStatus() === 'pending') {
            $targetMatch->setStatus('ready');
        }
    }

    private function clearSlot(TournamentMatch $targetMatch, string $slot): void
    {
        if ($slot === 'B') {
            $targetMatch->setTeamB(null);
            $targetMatch->setSeedB(null);
            $targetMatch->setByeSlotB(false);
        } else {
            $targetMatch->setTeamA(null);
            $targetMatch->setSeedA(null);
            $targetMatch->setByeSlotA(false);
        }

        if ($targetMatch->getStatus() === 'ready') {
            $targetMatch->setStatus('pending');
        }
    }

    /**
     * @param list<TournamentMatch> $matches
     */
    private function propagateByes(array $matches): void
    {
        $changed = true;
        $guard = 0;

        while ($changed && $guard < 30) {
            $changed = false;
            $guard++;

            foreach ($matches as $m) {
                if ($m->getStatus() === 'completed' || $m->getStatus() === 'bye') {
                    continue;
                }

                $teamA = $m->getTeamA();
                $teamB = $m->getTeamB();
                $byeA = $m->isByeSlotA();
                $byeB = $m->isByeSlotB();

                if ($byeA && $byeB) {
                    $m->setIsBye(true);
                    $m->setStatus('bye');
                    $m->setWinner(null);
                    $this->markIncomingBye($m->getNextWinnerMatch(), $m->getNextWinnerSlot());
                    $this->markIncomingBye($m->getNextLoserMatch(), $m->getNextLoserSlot());
                    $changed = true;
                } elseif ($teamA !== null && $byeB) {
                    $m->setIsBye(true);
                    $m->setStatus('bye');
                    $m->setWinner($teamA);
                    if ($m->getNextWinnerMatch() !== null) {
                        $this->placeTeamInSlot(
                            $m->getNextWinnerMatch(),
                            $m->getNextWinnerSlot() ?? 'A',
                            $teamA,
                            $m->getSeedA(),
                        );
                    }
                    $this->markIncomingBye($m->getNextLoserMatch(), $m->getNextLoserSlot());
                    $changed = true;
                } elseif ($teamB !== null && $byeA) {
                    $m->setIsBye(true);
                    $m->setStatus('bye');
                    $m->setWinner($teamB);
                    if ($m->getNextWinnerMatch() !== null) {
                        $this->placeTeamInSlot(
                            $m->getNextWinnerMatch(),
                            $m->getNextWinnerSlot() ?? 'A',
                            $teamB,
                            $m->getSeedB(),
                        );
                    }
                    $this->markIncomingBye($m->getNextLoserMatch(), $m->getNextLoserSlot());
                    $changed = true;
                } elseif ($teamA !== null && $teamB !== null && $m->getStatus() === 'pending') {
                    $m->setStatus('ready');
                    $changed = true;
                }
            }
        }
    }

    private function markIncomingBye(?TournamentMatch $targetMatch, ?string $slot): void
    {
        if ($targetMatch === null) {
            return;
        }
        if ($slot === 'B') {
            $targetMatch->setByeSlotB(true);
        } else {
            $targetMatch->setByeSlotA(true);
        }
    }

    /**
     * @param list<TournamentMatch> $allMatches
     */
    private function evaluateBracketCompletion(TournamentBracket $bracket, array $allMatches): void
    {
        $finalMatch = null;
        $thirdPlaceMatch = null;

        if ($bracket->getFormat() === 'double_elimination') {
            foreach ($allMatches as $m) {
                if ($m->getStage() === 'grand_final') {
                    $finalMatch = $m;
                    break;
                }
            }
        } else {
            $maxRound = 1;
            foreach ($allMatches as $m) {
                if ($m->getStage() === 'winners' && $m->getRoundNumber() >= $maxRound) {
                    $maxRound = $m->getRoundNumber();
                    $finalMatch = $m;
                } elseif ($m->getStage() === 'third_place') {
                    $thirdPlaceMatch = $m;
                }
            }
        }

        if ($finalMatch === null || $finalMatch->getStatus() !== 'completed' || $finalMatch->getWinner() === null) {
            return;
        }

        if ($thirdPlaceMatch !== null && !in_array($thirdPlaceMatch->getStatus(), ['completed', 'bye'], true)) {
            return;
        }

        $champion = $finalMatch->getWinner();
        $runnerUp = $finalMatch->getTeamA()?->getId() === $champion->getId()
            ? $finalMatch->getTeamB()
            : $finalMatch->getTeamA();

        $thirdPlace = null;
        if ($thirdPlaceMatch !== null && $thirdPlaceMatch->getWinner() !== null) {
            $thirdPlace = $thirdPlaceMatch->getWinner();
        } elseif ($bracket->getFormat() === 'double_elimination') {
            $maxLbRound = 0;
            $lbFinal = null;
            foreach ($allMatches as $m) {
                if ($m->getStage() === 'losers' && $m->getRoundNumber() > $maxLbRound) {
                    $maxLbRound = $m->getRoundNumber();
                    $lbFinal = $m;
                }
            }
            if ($lbFinal !== null && $lbFinal->getWinner() !== null) {
                $thirdPlace = $lbFinal->getTeamA()?->getId() === $lbFinal->getWinner()->getId()
                    ? $lbFinal->getTeamB()
                    : $lbFinal->getTeamA();
            }
        }

        $bracket->setChampionTeam($champion);
        $bracket->setRunnerUpTeam($runnerUp);
        $bracket->setThirdPlaceTeam($thirdPlace);
        $bracket->setStatus('completed');
        $bracket->touch();

        $tournament = $bracket->getTournament();
        if ($tournament !== null) {
            $tournament->setStatus('completed');
            $this->achievementService->onBracketCompleted($tournament, $bracket, $allMatches);
        }
    }
}
