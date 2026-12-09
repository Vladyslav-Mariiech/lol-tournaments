<?php

declare(strict_types=1);

namespace App\Service\League;

use App\Entity\Tournament;
use App\Entity\TournamentRegistration;

final class RankTierResolver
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

    public function extractTier(?string $lolRank): string
    {
        if (!$lolRank) {
            return 'Unranked';
        }
        $firstWord = ucfirst(strtolower(explode(' ', trim($lolRank))[0] ?? 'Unranked'));
        return isset(self::TIER_ORDER[$firstWord]) ? $firstWord : 'Unranked';
    }

    public function getTierSlug(?string $lolRank): string
    {
        return strtolower($this->extractTier($lolRank));
    }

    public function getTierOrder(?string $lolRank): int
    {
        return self::TIER_ORDER[$this->extractTier($lolRank)] ?? 0;
    }

    public function getRankCost(Tournament $tournament, ?string $lolRank): int
    {
        if ($tournament->getDraftMode() === 'free') {
            return 0;
        }
        $tier = $this->extractTier($lolRank);
        $savedCosts = $tournament->getRankCosts() ?? [];
        if (array_sum(array_map('intval', $savedCosts)) === 0) {
            $savedCosts = [];
        }
        $costs = array_merge(self::DEFAULT_RANK_COSTS, $savedCosts);
        return max(0, (int) ($costs[$tier] ?? 1));
    }

    public function getRegistrationCost(Tournament $tournament, TournamentRegistration $registration): int
    {
        if ($tournament->getDraftMode() === 'free') {
            return 0;
        }
        if ($registration->getCustomCost() !== null) {
            return max(0, $registration->getCustomCost());
        }
        return $this->getRankCost($tournament, $registration->getLolRank());
    }
}
