<?php

declare(strict_types=1);

namespace App\Service\Riot;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class RiotAccountStatsSyncService
{
    private const MAX_CACHED_MATCHES = 80;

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
    public function syncAccountById(int $accountId, int $matchSampleSize = 40): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, user_id, puuid, game_name, tag_line, region, lol_rank, stats_json
             FROM user_riot_league_accounts
             WHERE id = :id',
            ['id' => $accountId],
        );

        if (!$row) {
            return null;
        }

        $puuid = (string) ($row['puuid'] ?? '');
        $region = (string) ($row['region'] ?? 'euw1');
        $gameName = trim((string) ($row['game_name'] ?? ''));
        $tagLine = trim((string) ($row['tag_line'] ?? ''));

        $existingStats = [];
        if (!empty($row['stats_json'])) {
            $decoded = is_string($row['stats_json'])
                ? json_decode($row['stats_json'], true)
                : $row['stats_json'];
            if (is_array($decoded)) {
                $existingStats = $decoded;
            }
        }

        if ($puuid === '' || str_starts_with($puuid, 'dev-puuid-')) {
            $stats = $this->buildDevMockStats($accountId, (string) ($row['lol_rank'] ?? ''));
        } else {
            if ($gameName !== '' && $tagLine !== '') {
                $freshPuuid = $this->resolvePuuidByRiotId($gameName, $tagLine, $region);
                if ($freshPuuid !== null && $freshPuuid !== $puuid) {
                    $puuid = $freshPuuid;
                    $this->connection->executeStatement(
                        'UPDATE user_riot_league_accounts SET puuid = :puuid WHERE id = :id',
                        ['puuid' => $puuid, 'id' => $accountId],
                    );
                }
            }

            $stats = $this->fetchFromRiotApi($puuid, $region, $matchSampleSize, $existingStats);
        }

        $freshRank = $this->resolveDisplayRank($stats);

        if ($freshRank !== null) {
            $this->connection->executeStatement(
                'UPDATE user_riot_league_accounts
                 SET stats_json = :stats, lol_rank = :lolRank, stats_updated_at = NOW()
                 WHERE id = :id',
                [
                    'id' => $accountId,
                    'lolRank' => $freshRank,
                    'stats' => json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ],
            );

            if ($gameName !== '' && $tagLine !== '' && !empty($row['user_id'])) {
                $riotId = $gameName . '#' . $tagLine;
                try {
                    $this->connection->executeStatement(
                        "UPDATE tournament_registration r
                         SET lol_rank = :lolRank
                         FROM tournament t
                         WHERE r.tournament_id = t.id
                           AND t.status = 'registration'
                           AND r.user_id = :userId
                           AND LOWER(r.riot_id) = LOWER(:riotId)",
                        [
                            'lolRank' => $freshRank,
                            'userId' => (int) $row['user_id'],
                            'riotId' => $riotId,
                        ],
                    );
                } catch (\Throwable) {
                    // Игнорируем, если схема таблицы регистраций отличается
                }
            }
        } else {
            $this->connection->executeStatement(
                'UPDATE user_riot_league_accounts
                 SET stats_json = :stats, stats_updated_at = NOW()
                 WHERE id = :id',
                [
                    'id' => $accountId,
                    'stats' => json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ],
            );
        }

        return $stats;
    }

    public function syncAll(?int $tournamentId = null, int $sleepMs = 150): int
    {
        if ($tournamentId !== null) {
            $ids = $this->connection->fetchFirstColumn(
                "SELECT DISTINCT a.id
                 FROM user_riot_league_accounts a
                 INNER JOIN tournament_registration r
                   ON r.user_id = a.user_id AND LOWER(r.riot_id) = LOWER(CONCAT(a.game_name, '#', a.tag_line))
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

    public function hasPopulatedStats(mixed $rawStats): bool
    {
        if (is_string($rawStats)) {
            $rawStats = json_decode($rawStats, true);
        }

        if (!is_array($rawStats) || $rawStats === []) {
            return false;
        }

        return !empty($rawStats['solo'])
            || !empty($rawStats['flex'])
            || !empty($rawStats['mainRoles'])
            || !empty($rawStats['topChampions'])
            || ((int) ($rawStats['summonerLevel'] ?? 0)) > 0;
    }

    /**
     * @param array<string, mixed> $existingStats
     * @return array<string, mixed>
     */
    private function fetchFromRiotApi(string $puuid, string $rawRegion, int $matchSampleSize, array $existingStats): array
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
        if (!is_array($summoner)) {
            throw new \RuntimeException("Failed to fetch summoner profile from Riot API for PUUID {$puuid}.");
        }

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

        $totalMasteryScore = $this->riotGetInt(
            "https://{$platformHost}/lol/champion-mastery/v4/scores/by-puuid/" . rawurlencode($puuid),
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

        $cachedMatches = is_array($existingStats['cachedMatches'] ?? null)
            ? $existingStats['cachedMatches']
            : [];

        $matchIds = $this->riotGet(
            "https://{$regionalHost}/lol/match/v5/matches/by-puuid/" . rawurlencode($puuid) . "/ids?type=ranked&start=0&count={$matchSampleSize}",
            $apiKey,
        );

        $orderedCache = [];
        if (is_array($matchIds)) {
            foreach ($matchIds as $rawMatchId) {
                $matchId = (string) $rawMatchId;
                if ($matchId === '') {
                    continue;
                }

                if (isset($cachedMatches[$matchId]) && is_array($cachedMatches[$matchId])) {
                    $orderedCache[$matchId] = $cachedMatches[$matchId];
                    continue;
                }

                usleep(60000);
                $match = $this->riotGet(
                    "https://{$regionalHost}/lol/match/v5/matches/" . rawurlencode($matchId),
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
                    $orderedCache[$matchId] = [
                        'pos' => in_array($pos, ['TOP', 'JUNGLE', 'MIDDLE', 'BOTTOM', 'UTILITY'], true) ? $pos : '',
                        'k' => (int) ($p['kills'] ?? 0),
                        'd' => (int) ($p['deaths'] ?? 0),
                        'a' => (int) ($p['assists'] ?? 0),
                    ];
                    break;
                }
            }
        }

        // Добавляем более ранние закэшированные матчи до лимита MAX_CACHED_MATCHES
        foreach ($cachedMatches as $oldId => $oldEntry) {
            if (count($orderedCache) >= self::MAX_CACHED_MATCHES) {
                break;
            }
            if (!isset($orderedCache[$oldId]) && is_array($oldEntry)) {
                $orderedCache[(string) $oldId] = $oldEntry;
            }
        }

        $roleCounts = [];
        $kills = 0;
        $deaths = 0;
        $assists = 0;
        $parsedMatches = 0;

        foreach ($orderedCache as $entry) {
            $pos = (string) ($entry['pos'] ?? '');
            if ($pos !== '') {
                $roleCounts[$pos] = ($roleCounts[$pos] ?? 0) + 1;
            }
            $kills += (int) ($entry['k'] ?? 0);
            $deaths += (int) ($entry['d'] ?? 0);
            $assists += (int) ($entry['a'] ?? 0);
            ++$parsedMatches;
        }

        arsort($roleCounts);
        $totalRoleGames = array_sum($roleCounts);
        $rolePercentages = [];
        if ($totalRoleGames > 0) {
            foreach ($roleCounts as $role => $cnt) {
                $rolePercentages[$role] = (int) round(($cnt / $totalRoleGames) * 100);
            }
        }

        $mainRoles = array_slice(array_keys($roleCounts), 0, 2);

        return [
            'profileIconId' => (int) ($summoner['profileIconId'] ?? 29),
            'summonerLevel' => (int) ($summoner['summonerLevel'] ?? 0),
            'solo' => $solo,
            'flex' => $flex,
            'hotStreak' => (bool) ($solo['hotStreak'] ?? false),
            'mainRoles' => $mainRoles,
            'rolePercentages' => $rolePercentages,
            'topChampions' => $topChampions,
            'totalMasteryScore' => $totalMasteryScore,
            'recentKda' => $parsedMatches > 0
                ? round(($kills + $assists) / max(1, $deaths), 2)
                : null,
            'sampleGames' => $parsedMatches,
            'cachedMatches' => $orderedCache,
        ];
    }

    /**
     * @param array<string, mixed> $stats
     */
    private function resolveDisplayRank(array $stats): ?string
    {
        $entry = $stats['solo'] ?? $stats['flex'] ?? null;
        if (!is_array($entry) || empty($entry['tier'])) {
            return null;
        }

        $tier = (string) $entry['tier'];
        $division = (string) ($entry['division'] ?? '');
        $lp = (int) ($entry['lp'] ?? 0);

        if (in_array(strtoupper($tier), ['MASTER', 'GRANDMASTER', 'CHALLENGER'], true) || $division === '') {
            return sprintf('%s (%d LP)', $tier, $lp);
        }

        return sprintf('%s %s (%d LP)', $tier, $division, $lp);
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
        $pair = $rolePairs[$seed % count($rolePairs)];
        $primaryPct = 55 + ($seed % 22);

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
            'mainRoles' => $pair,
            'rolePercentages' => [
                $pair[0] => $primaryPct,
                $pair[1] => 100 - $primaryPct,
            ],
            'topChampions' => [
                ['championId' => $champs[0], 'masteryLevel' => 14 + ($seed % 18), 'masteryPoints' => 180000 + ($seed * 19000)],
                ['championId' => $champs[1], 'masteryLevel' => 9 + ($seed % 11), 'masteryPoints' => 95000 + ($seed * 11000)],
                ['championId' => $champs[2], 'masteryLevel' => 6 + ($seed % 8), 'masteryPoints' => 52000 + ($seed * 7000)],
            ],
            'totalMasteryScore' => 140 + (($seed * 37) % 380),
            'recentKda' => round(2.1 + (($seed % 25) / 10), 2),
            'sampleGames' => 40,
        ];
    }

    private function resolvePuuidByRiotId(string $gameName, string $tagLine, string $rawRegion): ?string
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            return null;
        }

        $regionKey = strtolower(trim($rawRegion));
        $regionalHost = self::REGIONAL_HOSTS[$regionKey] ?? 'europe.api.riotgames.com';

        $account = $this->riotGet(
            sprintf(
                'https://%s/riot/account/v1/accounts/by-riot-id/%s/%s',
                $regionalHost,
                rawurlencode($gameName),
                rawurlencode($tagLine),
            ),
            $apiKey,
        );

        return is_array($account) && !empty($account['puuid']) ? (string) $account['puuid'] : null;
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

    private function riotGetInt(string $url, string $apiKey): ?int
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

        $decoded = json_decode($response->getContent(false), true);
        return is_numeric($decoded) ? (int) $decoded : null;
    }

    private function resolveApiKey(): string
    {
        return (string) ($_ENV['RIOT_API_KEY'] ?? $_SERVER['RIOT_API_KEY'] ?? getenv('RIOT_API_KEY') ?: '');
    }
}
