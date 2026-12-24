<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Riot\RiotAccountStatsSyncService;
use App\Service\TournamentEventPublisher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class DeferredRiotStatsSyncSubscriber implements EventSubscriberInterface
{
    /** @var list<array{accountId: int, tournamentId: int}> */
    private array $queue = [];

    public function __construct(
        private readonly RiotAccountStatsSyncService $statsSyncService,
        private readonly TournamentEventPublisher $eventPublisher,
    ) {}

    public function enqueue(int $accountId, int $tournamentId): void
    {
        foreach ($this->queue as $item) {
            if ($item['accountId'] === $accountId && $item['tournamentId'] === $tournamentId) {
                return;
            }
        }
        $this->queue[] = [
            'accountId' => $accountId,
            'tournamentId' => $tournamentId,
        ];
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => ['onKernelTerminate', -10],
        ];
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        if ($this->queue === []) {
            return;
        }

        $items = $this->queue;
        $this->queue = [];

        foreach ($items as $item) {
            try {
                $this->statsSyncService->syncAccountById($item['accountId']);
                $this->eventPublisher->publishTournamentChanged($item['tournamentId'], 'registration_stats_synced');
            } catch (\Throwable) {
                // Фоновая синхронизация не должна ломать завершение воркера
            }
        }
    }
}
