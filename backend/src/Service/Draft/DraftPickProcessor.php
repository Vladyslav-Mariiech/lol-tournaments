<?php

declare(strict_types=1);

namespace App\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Service\Achievement\AchievementService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class DraftPickProcessor
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DraftStateBuilder $stateBuilder,
    ) {}

    public function makePick(Tournament $tournament, int $registrationId): DraftPick
    {
        return $this->em->wrapInTransaction(function () use ($tournament, $registrationId): DraftPick {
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
        $pick->setRegistration($reg);
        $pick->setCost($availableMap[$registrationId]['cost']);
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
}
