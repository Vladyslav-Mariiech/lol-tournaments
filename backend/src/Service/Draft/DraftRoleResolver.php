<?php

declare(strict_types=1);

namespace App\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\TournamentRegistration;

final class DraftRoleResolver
{
    public const CANONICAL_ROLES = ['top', 'jungle', 'middle', 'bottom', 'utility'];

    public function normalizeRole(?string $role): ?string
    {
        if ($role === null) {
            return null;
        }

        return match (strtolower(trim($role))) {
            'top' => 'top',
            'jungle', 'jg' => 'jungle',
            'middle', 'mid' => 'middle',
            'bottom', 'bot', 'adc' => 'bottom',
            'utility', 'support', 'sup' => 'utility',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public function extractPreferredRoles(TournamentRegistration $reg): array
    {
        $user = $reg->getUser();
        $targetAcc = $user?->getPrimaryRiotLeagueAccount();
        $regRiotId = $reg->getRiotId();

        if ($regRiotId !== null && $user !== null) {
            foreach ($user->getRiotLeagueAccounts() as $acc) {
                if (!$acc->isUnlinked() && strcasecmp($acc->getRiotId(), $regRiotId) === 0) {
                    $targetAcc = $acc;
                    break;
                }
            }
        }

        $rawStats = $targetAcc?->getStatsJson();
        if (is_string($rawStats)) {
            $decoded = json_decode($rawStats, true);
            $rawStats = is_array($decoded) ? $decoded : null;
        }

        $candidates = [];
        if (is_array($rawStats) && isset($rawStats['mainRoles']) && is_array($rawStats['mainRoles'])) {
            $candidates = [...$candidates, ...$rawStats['mainRoles']];
        }
        if ($user !== null) {
            $candidates = [...$candidates, ...$user->getPreferredRoles()];
        }

        $result = [];
        foreach ($candidates as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $canonical = $this->normalizeRole($raw);
            if ($canonical !== null && !in_array($canonical, $result, true)) {
                $result[] = $canonical;
            }
            if (count($result) >= 2) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $occupiedRoles
     */
    public function resolveBestOpenRole(
        TournamentRegistration $reg,
        array $occupiedRoles,
        ?string $explicitRole = null,
    ): string {
        $occupied = [];
        foreach ($occupiedRoles as $r) {
            $norm = $this->normalizeRole($r);
            if ($norm !== null && !in_array($norm, $occupied, true)) {
                $occupied[] = $norm;
            }
        }

        $explicit = $this->normalizeRole($explicitRole);
        if ($explicit !== null && !in_array($explicit, $occupied, true)) {
            return $explicit;
        }

        foreach ($this->extractPreferredRoles($reg) as $pref) {
            if (!in_array($pref, $occupied, true)) {
                return $pref;
            }
        }

        foreach (self::CANONICAL_ROLES as $role) {
            if (!in_array($role, $occupied, true)) {
                return $role;
            }
        }

        return 'top';
    }

    /**
     * Гарантирует, что у капитана и всех выбранных игроков команды назначены
     * валидные и непересекающиеся роли из набора top/jungle/middle/bottom/utility.
     *
     * @param list<DraftPick> $filledPicks
     * @return array{captainRole: string, pickRoles: array<int, string>}
     */
    public function ensureTeamRoles(DraftTeam $team, array $filledPicks): array
    {
        $occupied = [];

        $capRole = $this->normalizeRole($team->getCaptainRole());
        if ($capRole === null || in_array($capRole, $occupied, true)) {
            $capRole = $this->resolveBestOpenRole($team->getCaptain(), $occupied);
            $team->setCaptainRole($capRole);
        }
        $occupied[] = $capRole;

        $pickRoles = [];
        foreach ($filledPicks as $pick) {
            $reg = $pick->getRegistration();
            if ($reg === null) {
                continue;
            }

            $role = $this->normalizeRole($pick->getAssignedRole());
            if ($role === null || in_array($role, $occupied, true)) {
                $role = $this->resolveBestOpenRole($reg, $occupied);
                $pick->setAssignedRole($role);
            }
            $occupied[] = $role;

            if ($pick->getId() !== null) {
                $pickRoles[$pick->getId()] = $role;
            }
        }

        return [
            'captainRole' => $capRole,
            'pickRoles' => $pickRoles,
        ];
    }
}