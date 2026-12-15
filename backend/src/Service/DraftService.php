<?php

namespace App\Service;

use App\Entity\DraftPick;
use App\Entity\Tournament;
use App\Service\Draft\DraftInitializer;
use App\Service\Draft\DraftPickProcessor;
use App\Service\Draft\DraftStateBuilder;
use App\Service\League\RankTierResolver;

class DraftService
{
    public const DEFAULT_RANK_COSTS = RankTierResolver::DEFAULT_RANK_COSTS;

    public function __construct(
        private readonly DraftInitializer $initializer,
        private readonly DraftPickProcessor $pickProcessor,
        private readonly DraftStateBuilder $stateBuilder,
        private readonly RankTierResolver $rankResolver,
    ) {}

    public function extractTier(?string $lolRank): string
    {
        return $this->rankResolver->extractTier($lolRank);
    }

    public function getRankCost(Tournament $tournament, ?string $lolRank): int
    {
        return $this->rankResolver->getRankCost($tournament, $lolRank);
    }

    /**
     * @param list<int> $captainRegistrationIds
     */
    public function initializeDraft(
        Tournament $tournament,
        int $teamCount,
        string $draftMode = 'budget',
        int $teamBudget = 30,
        ?array $customRankCosts = null,
        array $captainRegistrationIds = [],
        bool $autoLaunch = false,
    ): void {
        $this->initializer->initialize(
            $tournament,
            $teamCount,
            $draftMode,
            $teamBudget,
            $customRankCosts,
            $captainRegistrationIds,
            $autoLaunch,
        );
    }

    public function advanceFromRankCheck(Tournament $tournament): void
    {
        $this->initializer->advanceFromRankCheck($tournament);
    }

    public function rollTieBreaker(
        Tournament $tournament,
        ?int $teamId = null,
        bool $rollAll = false,
        ?string $rerollGroup = null,
        bool $allowAdminOverride = false,
    ): void {
        $this->initializer->rollTieBreaker($tournament, $teamId, $rollAll, $rerollGroup, $allowAdminOverride);
    }

    public function setCaptainReady(Tournament $tournament, int $teamId, bool $isReady = true): void
    {
        $this->initializer->setCaptainReady($tournament, $teamId, $isReady);
    }

    /**
     * @param list<int> $orderedTeamIds
     */
    public function reorderSeeds(Tournament $tournament, array $orderedTeamIds): void
    {
        $this->initializer->reorderSeeds($tournament, $orderedTeamIds);
    }

    public function launchLiveDraft(Tournament $tournament, bool $force = false): void
    {
        $this->initializer->launchLiveDraft($tournament, $force);
    }

    public function resetDraft(Tournament $tournament): void
    {
        $this->initializer->reset($tournament);
    }

    public function makePick(Tournament $tournament, int $registrationId, ?string $targetRole = null): DraftPick
    {
        return $this->pickProcessor->makePick($tournament, $registrationId, $targetRole);
    }

    public function autoPick(Tournament $tournament, bool $completeAll = false): int
    {
        return $this->pickProcessor->autoPick($tournament, $completeAll);
    }

    public function assignMemberRole(
        Tournament $tournament,
        int $teamId,
        int $registrationId,
        string $targetRole,
    ): void {
        $this->pickProcessor->assignMemberRole($tournament, $teamId, $registrationId, $targetRole);
    }

    public function buildState(Tournament $tournament): array
    {
        return $this->stateBuilder->build($tournament);
    }
}
