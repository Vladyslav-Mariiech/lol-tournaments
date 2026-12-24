<?php

declare(strict_types=1);

namespace App\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class DraftPickProcessor
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DraftStateBuilder $stateBuilder,
        private readonly DraftRoleResolver $roleResolver,
    ) {}

    public function makePick(Tournament $tournament, int $registrationId, ?string $targetRole = null): DraftPick
    {
        return $this->em->wrapInTransaction(function () use ($tournament, $registrationId, $targetRole): DraftPick {
            $this->em->lock($tournament, LockMode::PESSIMISTIC_WRITE);

            $state = $this->stateBuilder->build($tournament);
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
            $team = $pick->getTeam();
            $existingTeamPicks = array_values(array_filter(
                $this->em->getRepository(DraftPick::class)->findBy(['team' => $team], ['pickNumber' => 'ASC']),
                static fn (DraftPick $p): bool => $p->getRegistration() !== null
            ));
            $resolvedRoles = $this->roleResolver->ensureTeamRoles($team, $existingTeamPicks);
            $occupiedRoles = [$resolvedRoles['captainRole'], ...array_values($resolvedRoles['pickRoles'])];

            $pick->setRegistration($reg);
            $pick->setCost($availableMap[$registrationId]['cost']);
            $pick->setAssignedRole($this->roleResolver->resolveBestOpenRole($reg, $occupiedRoles, $targetRole));
            $pick->setPickedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            $remainingOpen = $this->em->getRepository(DraftPick::class)->count([
                'tournament' => $tournament,
                'registration' => null,
            ]);
            if ($remainingOpen <= 1) {
                $tournament->setStatus('active');
            }

            $this->em->flush();

            return $pick;
        });
    }

    public function autoPick(Tournament $tournament, bool $completeAll = false): int
    {
        $made = 0;
        do {
            $state = $this->stateBuilder->build($tournament);
            if ($state['currentPick'] === null) {
                break;
            }

            $affordable = array_values(array_filter(
                $state['pool'],
                static fn (array $p): bool => $p['canAfford']
            ));

            $candidates = $affordable !== [] ? $affordable : $state['pool'];
            if ($candidates === []) {
                break;
            }

            usort($candidates, static fn (array $a, array $b): int => $b['tierOrder'] <=> $a['tierOrder']);
            $chosen = $candidates[0];

            $this->makePick($tournament, $chosen['id']);
            $made++;
        } while ($completeAll);

        return $made;
    }

    public function assignMemberRole(
        Tournament $tournament,
        int $teamId,
        int $registrationId,
        string $targetRole,
    ): void {
        $this->em->wrapInTransaction(function () use ($tournament, $teamId, $registrationId, $targetRole): void {
            $this->em->lock($tournament, LockMode::PESSIMISTIC_WRITE);

            $normalizedTarget = $this->roleResolver->normalizeRole($targetRole);
            if ($normalizedTarget === null) {
                throw new \InvalidArgumentException('Некорректная роль.');
            }

            /** @var DraftTeam|null $team */
            $team = $this->em->getRepository(DraftTeam::class)->find($teamId);
            if (!$team || $team->getTournament()?->getId() !== $tournament->getId()) {
                throw new \RuntimeException('Команда не найдена в этом турнире.');
            }

            /** @var DraftPick[] $allTeamPicks */
            $allTeamPicks = $this->em->getRepository(DraftPick::class)->findBy(
                ['team' => $team],
                ['pickNumber' => 'ASC']
            );
            $filledPicks = array_values(array_filter(
                $allTeamPicks,
                static fn (DraftPick $p): bool => $p->getRegistration() !== null
            ));

            $this->roleResolver->ensureTeamRoles($team, $filledPicks);

            $movingIsCaptain = $team->getCaptain()?->getId() === $registrationId;
            $movingPick = null;
            $oldRole = null;

            if ($movingIsCaptain) {
                $oldRole = $team->getCaptainRole();
            } else {
                foreach ($filledPicks as $p) {
                    if ($p->getRegistration()?->getId() === $registrationId) {
                        $movingPick = $p;
                        $oldRole = $p->getAssignedRole();
                        break;
                    }
                }
            }

            if ($oldRole === null) {
                throw new \RuntimeException('Игрок не найден в составе этой команды.');
            }

            if ($oldRole === $normalizedTarget) {
                return;
            }

            // Если целевой слот занят другим игроком этой же команды — меняем их местами
            if (!$movingIsCaptain && $team->getCaptainRole() === $normalizedTarget) {
                $team->setCaptainRole($oldRole);
            } else {
                foreach ($filledPicks as $p) {
                    if ($p !== $movingPick && $p->getAssignedRole() === $normalizedTarget) {
                        $p->setAssignedRole($oldRole);
                        break;
                    }
                }
            }

            if ($movingIsCaptain) {
                $team->setCaptainRole($normalizedTarget);
            } elseif ($movingPick !== null) {
                $movingPick->setAssignedRole($normalizedTarget);
            }

            $this->em->flush();
        });
    }
}
