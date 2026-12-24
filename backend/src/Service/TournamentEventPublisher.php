<?php

namespace App\Service;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

readonly class TournamentEventPublisher
{
    public function __construct(
        private HubInterface $hub,
    ) {
    }

    /**
     * @param list<string> $topics
     * @param array<string, mixed> $payload
     */
    public function publish(array $topics, array $payload): void
    {
        try {
            $this->hub->publish(new Update(
                $topics,
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ));
        } catch (\Throwable) {
            // Live notification failure must not break the primary request
        }
    }

    public function publishTournamentChanged(int $tournamentId, string $type): void
    {
        $this->publish(
            ['/tournaments/events', sprintf('/tournaments/%d', $tournamentId), '/admin/events'],
            [
                'type' => $type,
                'tournamentId' => $tournamentId,
            ],
        );
    }
}
