<?php

declare(strict_types=1);

namespace App\Service\Riot;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class RiotAccountStatsSyncService
{
    private const PLATFORM_HOSTS = [
        'ru' => 'ru.api.riotgames.com',
        'ru1' => 'ru.api.riotgames.com',
        'euw' => 'euw1.api.riotgames.com',
        'euw1' => 'euw1.api.riotgames.com',
        'eune' => 'eun1.api.riotgames.com',
        'eun1' => 'eun1.api.riotgames.com',
        'na' => 'na1.api.riotgames.com',
        'na1' => 'na1.api.riotgames.com',
        'kr' => 'kr.api.riotgames.com',
        'tr' => 'tr1.api.riotgames.com',
        'tr1' => 'tr1.api.riotgames.com',
        'br' => 'br1.api.riotgames.com',
        'br1' => 'br1.api.riotgames.com',
    ];

    private const REGIONAL_HOSTS = [
        'ru' => 'europe.api.riotgames.com',
        'ru1' => 'europe.api.riotgames.com',
        'euw' => 'europe.api.riotgames.com',
        'euw1' => 'europe.api.riotgames.com',
        'eune' => 'europe.api.riotgames.com',
        'eun1' => 'europe.api.riotgames.com',
        'tr' => 'europe.api.riotgames.com',
        'tr1' => 'europe.api.riotgames.com',
        'na' => 'americas.api.riotgames.com',
        'na1' => 'americas.api.riotgames.com',
        'br' => 'americas.api.riotgames.com',
        'br1' => 'americas.api.riotgames.com',
        'kr' => 'asia.api.riotgames.com',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function syncAccountById(int $accountId, int $matchSampleSize = 12): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, puuid, region, lol_rank FROM user_riot_league_accounts WHERE id = :id',
            ['id' => $accountId],
        );

        if (!$row) {
            return null;
        }

        $puuid = (string) ($row['puuid'] ?? '');
        if ($puuid === '' || str_starts_with($puuid, 'dev-puuid-')) {
            $stats = $this->buildDevMockStats($accountId, (string) ($row['lol_rank'] ?? ''));
        } else {
            $stats = $this->fetchFromRiotApi($puuid, (string) ($row['region'] ?? 'euw1'), $matchSampleSize);
        }

        $this->connection->executeStatement(
            'UPDATE user_riot_league_accounts
             SET stats_json = :stats, stats_updated_at = NOW()
             WHERE id = :id',
            [
                'id' => $accountId,
                'stats' => json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ],
        );

        return $stats;
    }

    public function syncAll(?int $tournamentId = null, int $sleepMs = 150): int
    {
        if ($tournamentId !== null) {
            $fkColumn = $this->connection->fetchOne(
                "SELECT kcu.column_name
                 FROM information_schema.table_constraints tc
                 JOIN information_schema.key_column_usage kcu
                   ON tc.constraint_name = kcu.constraint_name
                 JOIN information_schema.constraint_column_usage ccu
                   ON ccu.constraint_name = tc.constraint_name
                 WHERE tc.constraint_type = 'FOREIGN KEY'
                   AND tc.table_name = 'tournament_registrations'
                   AND ccu.table_name = 'user_riot_league_accounts'
                 LIMIT 1",
            );

            if (!is_string($fkColumn) || $fkColumn === '') {
                throw new \RuntimeException('Could not resolve FK column from tournament_registrations to user_riot_league_accounts.');
            }

            $ids = $this->connection->fetchFirstColumn(
                "SELECT DISTINCT a.id
                 FROM user_riot_league_accounts a
                 INNER JOIN tournament_registrations r ON r.\"{$fkColumn}\" = a.id
                 WHERE r.tournament_id = :tid AND a.is_unlinked = false",
                ['tid' => $tournamentId],
            );
        } else {
            $ids = $this->connection->fetchFirstColumn(
                'SELECT id FROM user_riot_league_accounts WHERE is_unlinked = false ORDER BY id ASC',
            );
        }

        $synced = 0;
        foreach ($ids as $id) {
            if ($this->syncAccountById((int) $id) !== null) {
                ++$synced;
            }
            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        return $synced;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchFromRiotApi(string $puuid, string $rawRegion, int $matchSampleSize): array
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            throw new \RuntimeException('RIOT_API_KEY is not configured in environment.');
        }

        $regionKey = strtolower(trim($rawRegion));
        $platformHost = self::PLATFORM_HOSTS[$regionKey] ?? 'euw1.api.riotgames.com';
        $regionalHost = self::REGIONAL_HOSTS[$regionKey] ?? 'europe.api.riotgames.com';

        $summoner = $this->riotGet(
            "https://{$platformHost}/lol/summoner/v4/summoners/by-puuid/" . rawurlencode($puuid),
            $apiKey,
        );

        $entries = $this->riotGet(
            "https://{$platformHost}/lol/league/v4/entries/by-puuid/" . rawurlencode($puuid),
            $apiKey,
        );
        $solo = null;
        $flex = null;
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                $queue = $entry['queueType'] ?? '';
                if ($queue === 'RANKED_SOLO_5x5') {
                    $solo = $this->formatLeagueEntry($entry);
                } elseif ($queue === 'RANKED_FLEX_SR') {
                    $flex = $this->formatLeagueEntry($entry);
                }
            }
        }

        $masteries = $this->riotGet(
            "https://{$platformHost}/lol/champion-mastery/v4/champion-masteries/by-puuid/" . rawurlencode($puuid) . '/top?count=3',
            $apiKey,
        );
        $topChampions = [];
        if (is_array($masteries)) {
            foreach ($masteries as $m) {
                $topChampions[] = [
                    'championId' => (int) ($m['championId'] ?? 0),
                    'masteryLevel' => (int) ($m['championLevel'] ?? 0),
                    'masteryPoints' => (int) ($m['championPoints'] ?? 0),
                ];
            }
        }

        $matchIds = $this->riotGet(
            "https://{$regionalHost}/lol/match/v5/matches/by-puuid/" . rawurlencode($puuid) . "/ids?queue=420&start=0&count={$matchSampleSize}",
            $apiKey,
        );

        $roleCounts = [];
        $kills = 0;
        $deaths = 0;
        $assists = 0;
        $parsedMatches = 0;

        if (is_array($matchIds)) {
            foreach ($matchIds as $matchId) {
                $match = $this->riotGet(
                    "https://{$regionalHost}/lol/match/v5/matches/" . rawurlencode((string) $matchId),
                    $apiKey,
                );
                $participants = $match['info']['participants'] ?? null;
                if (!is_array($participants)) {
                    continue;
                }

                foreach ($participants as $p) {
                    if (($p['puuid'] ?? '') !== $puuid) {
                        continue;
                    }
                    $pos = strtoupper((string) ($p['teamPosition'] ?? ''));
                    if (in_array($pos, ['TOP', 'JUNGLE', 'MIDDLE', 'BOTTOM', 'UTILITY'], true)) {
                        $roleCounts[$pos] = ($roleCounts[$pos] ?? 0) + 1;
                    }
                    $kills += (int) ($p['kills'] ?? 0);
                    $deaths += (int) ($p['deaths'] ?? 0);
                    $assists += (int) ($p['assists'] ?? 0);
                    ++$parsedMatches;
                    break;
                }
            }
        }

        arsort($roleCounts);
        $mainRoles = array_slice(array_keys($roleCounts), 0, 2);

        return [
            'profileIconId' => (int) ($summoner['profileIconId'] ?? 29),
            'summonerLevel' => (int) ($summoner['summonerLevel'] ?? 0),
            'solo' => $solo,
            'flex' => $flex,
            'hotStreak' => (bool) ($solo['hotStreak'] ?? false),
            'mainRoles' => $mainRoles,
            'topChampions' => $topChampions,
            'recentKda' => $parsedMatches > 0
                ? round(($kills + $assists) / max(1, $deaths), 2)
                : null,
            'sampleGames' => $parsedMatches,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function formatLeagueEntry(array $entry): array
    {
        $wins = (int) ($entry['wins'] ?? 0);
        $losses = (int) ($entry['losses'] ?? 0);
        $games = $wins + $losses;

        return [
            'tier' => ucfirst(strtolower((string) ($entry['tier'] ?? ''))),
            'division' => (string) ($entry['rank'] ?? ''),
            'lp' => (int) ($entry['leaguePoints'] ?? 0),
            'wins' => $wins,
            'losses' => $losses,
            'games' => $games,
            'winrate' => $games > 0 ? round(($wins / $games) * 100, 1) : 0.0,
            'hotStreak' => (bool) ($entry['hotStreak'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDevMockStats(int $seed, string $lolRank): array
    {
        $rolePairs = [
            ['TOP', 'JUNGLE'],
            ['JUNGLE', 'TOP'],
            ['MIDDLE', 'BOTTOM'],
            ['BOTTOM', 'MIDDLE'],
            ['UTILITY', 'MIDDLE'],
            ['TOP', 'MIDDLE'],
            ['BOTTOM', 'UTILITY'],
        ];

        $championPools = [
            [266, 122, 86],
            [64, 234, 120],
            [157, 777, 103],
            [222, 145, 81],
            [412, 89, 267],
            [84, 238, 131],
            [51, 202, 236],
        ];

        $wins = 35 + (($seed * 17) % 110);
        $losses = 30 + (($seed * 13) % 95);
        $games = $wins + $losses;
        $champs = $championPools[$seed % count($championPools)];

        return [
            'profileIconId' => 500 + ($seed % 60),
            'summonerLevel' => 85 + (($seed * 29) % 420),
            'solo' => [
                'tier' => strtok($lolRank, ' ') ?: 'Gold',
                'division' => 'II',
                'lp' => 50,
                'wins' => $wins,
                'losses' => $losses,
                'games' => $games,
                'winrate' => round(($wins / $games) * 100, 1),
                'hotStreak' => ($seed % 4) === 0,
            ],
            'flex' => null,
            'hotStreak' => ($seed % 4) === 0,
            'mainRoles' => $rolePairs[$seed % count($rolePairs)],
            'topChampions' => [
                ['championId' => $champs[0], 'masteryLevel' => 14 + ($seed % 18), 'masteryPoints' => 180000 + ($seed * 19000)],
                ['championId' => $champs[1], 'masteryLevel' => 9 + ($seed % 11), 'masteryPoints' => 95000 + ($seed * 11000)],
                ['championId' => $champs[2], 'masteryLevel' => 6 + ($seed % 8), 'masteryPoints' => 52000 + ($seed * 7000)],
            ],
            'recentKda' => round(2.1 + (($seed % 25) / 10), 2),
            'sampleGames' => 12,
        ];
    }

    /**
     * @return array<mixed>|null
     */
    private function riotGet(string $url, string $apiKey): ?array
    {
        $response = $this->httpClient->request('GET', $url, [
            'headers' => [
                'X-Riot-Token' => $apiKey,
                'Accept' => 'application/json',
            ],
            'timeout' => 10,
        ]);

        $status = $response->getStatusCode();
        if ($status === 429) {
            $retryAfter = (int) ($response->getHeaders(false)['retry-after'][0] ?? 2);
            sleep(max(1, min(10, $retryAfter)));
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['X-Riot-Token' => $apiKey, 'Accept' => 'application/json'],
                'timeout' => 10,
            ]);
            $status = $response->getStatusCode();
        }

        if ($status < 200 || $status >= 300) {
            return null;
        }

        return $response->toArray(false);
    }

    private function resolveApiKey(): string
    {
        return (string) ($_ENV['RIOT_API_KEY'] ?? $_SERVER['RIOT_API_KEY'] ?? getenv('RIOT_API_KEY') ?: '');
    }
}
