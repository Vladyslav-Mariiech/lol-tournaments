<?php

declare(strict_types=1);

namespace App\Service\Drafter;

use App\Entity\ChampionDraftSession;
use App\Entity\DraftPick;
use App\Entity\TournamentMatch;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

final class ChampionDrafterService
{
    public const TURN_DURATION_SECONDS = 30;
    public const BOT_SEAT_TOKEN = 'bot_opponent';

    /**
     * Fallback pool of valid Data Dragon champion IDs if client doesn't send candidates.
     *
     * @var list<string>
     */
    private const FALLBACK_BOT_CHAMPIONS = [
        'Aatrox', 'Ahri', 'Akali', 'Alistar', 'Amumu', 'Anivia', 'Annie', 'Aphelios',
        'Ashe', 'Azir', 'Bard', 'Blitzcrank', 'Braum', 'Caitlyn', 'Camille', 'Cassiopeia',
        'Darius', 'Diana', 'Draven', 'Ekko', 'Ezreal', 'Fiora', 'Galio', 'Garen',
        'Gnar', 'Gragas', 'Gwen', 'Hecarim', 'Irelia', 'Janna', 'JarvanIV', 'Jax',
        'Jayce', 'Jhin', 'Jinx', 'Kaisa', 'Karma', 'Katarina', 'Kayn', 'Khazix',
        'Kindred', 'KSante', 'LeBlanc', 'LeeSin', 'Leona', 'Lillia', 'Lucian', 'Lulu',
        'Lux', 'Malphite', 'Maokai', 'MissFortune', 'Morgana', 'Nautilus', 'Nidalee',
        'Orianna', 'Ornn', 'Pantheon', 'Poppy', 'Pyke', 'Rakan', 'Renekton', 'Riven',
        'Rumble', 'Sejuani', 'Senna', 'Sett', 'Shen', 'Sivir', 'Sylas', 'Syndra',
        'Thresh', 'Tristana', 'TwistedFate', 'Varus', 'Vayne', 'Veigar', 'Vi', 'Viego',
        'Viktor', 'Vladimir', 'Volibear', 'Xayah', 'XinZhao', 'Yasuo', 'Yone', 'Zac',
        'Zed', 'Zeri', 'Ziggs', 'Zilean', 'Zoe', 'Zyra',
    ];

    /**
     * Standard 20-step LoL tournament draft order.
     *
     * @var list<array{side: 'blue'|'red', action: 'ban'|'pick', slot: int}>
     */
    public const DRAFT_SEQUENCE = [
        // Ban Phase 1
        ['side' => 'blue', 'action' => 'ban', 'slot' => 0],
        ['side' => 'red', 'action' => 'ban', 'slot' => 0],
        ['side' => 'blue', 'action' => 'ban', 'slot' => 1],
        ['side' => 'red', 'action' => 'ban', 'slot' => 1],
        ['side' => 'blue', 'action' => 'ban', 'slot' => 2],
        ['side' => 'red', 'action' => 'ban', 'slot' => 2],
        // Pick Phase 1
        ['side' => 'blue', 'action' => 'pick', 'slot' => 0],
        ['side' => 'red', 'action' => 'pick', 'slot' => 0],
        ['side' => 'red', 'action' => 'pick', 'slot' => 1],
        ['side' => 'blue', 'action' => 'pick', 'slot' => 1],
        ['side' => 'blue', 'action' => 'pick', 'slot' => 2],
        ['side' => 'red', 'action' => 'pick', 'slot' => 2],
        // Ban Phase 2
        ['side' => 'red', 'action' => 'ban', 'slot' => 3],
        ['side' => 'blue', 'action' => 'ban', 'slot' => 3],
        ['side' => 'red', 'action' => 'ban', 'slot' => 4],
        ['side' => 'blue', 'action' => 'ban', 'slot' => 4],
        // Pick Phase 2
        ['side' => 'red', 'action' => 'pick', 'slot' => 3],
        ['side' => 'blue', 'action' => 'pick', 'slot' => 3],
        ['side' => 'blue', 'action' => 'pick', 'slot' => 4],
        ['side' => 'red', 'action' => 'pick', 'slot' => 4],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @param list<string> $disabledChampions
     */
    public function createSession(
        string $team1Name,
        string $team2Name,
        string $mode = 'normal',
        string $pickMode = 'default',
        int $gamesCount = 1,
        array $disabledChampions = [],
        ?User $creator = null,
        ?TournamentMatch $tournamentMatch = null,
    ): ChampionDraftSession {
        $t1 = mb_substr(trim($team1Name) !== '' ? trim($team1Name) : 'Team 1', 0, 80);
        $t2 = mb_substr(trim($team2Name) !== '' ? trim($team2Name) : 'Team 2', 0, 80);

        $validModes = ['normal', 'fearless', 'ironman'];
        if (!in_array($mode, $validModes, true)) {
            $mode = 'normal';
        }

        $validPickModes = ['default', 'first_selection'];
        if (!in_array($pickMode, $validPickModes, true)) {
            $pickMode = 'default';
        }

        $gamesCount = max(1, min(5, $gamesCount));

        $cleanDisabled = [];
        foreach ($disabledChampions as $champId) {
            if (is_string($champId)) {
                $trimmed = trim($champId);
                if ($trimmed !== '' && $trimmed !== 'none') {
                    $cleanDisabled[] = $trimmed;
                }
            }
        }
        $cleanDisabled = array_values(array_unique($cleanDisabled));

        $session = new ChampionDraftSession();
        $session->setSlug($this->generateUniqueSlug());
        $session->setTeam1Name($t1);
        $session->setTeam2Name($t2);
        $session->setMode($mode);
        $session->setPickMode($pickMode);
        $session->setGamesCount($gamesCount);
        $session->setDisabledChampions($cleanDisabled);
        $session->setCreatedBy($creator);
        $session->setTournamentMatch($tournamentMatch);

        $initialGames = [];
        for ($g = 1; $g <= $gamesCount; $g++) {
            $isSwapped = ($g % 2 === 0);
            $blueTeam = $isSwapped ? 'team2' : 'team1';
            $redTeam = $isSwapped ? 'team1' : 'team2';
            $initialStatus = ($g === 1 && $pickMode === 'first_selection')
                ? 'side_select'
                : 'waiting_ready';

            $initialGames[] = $this->createEmptyGame($g, $blueTeam, $redTeam, $initialStatus);
        }

        $session->setGames($initialGames);
        $session->setStatus('lobby');

        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    public function getOrCreateForMatch(
        TournamentMatch $match,
        ?User $creator = null,
        ?string $mode = null,
    ): ChampionDraftSession {
        $existing = $this->em->getRepository(ChampionDraftSession::class)->findOneBy([
            'tournamentMatch' => $match,
        ]);

        $team1Name = mb_substr(trim($match->getTeamA()?->getName() ?? 'Team 1') ?: 'Team 1', 0, 80);
        $team2Name = mb_substr(trim($match->getTeamB()?->getName() ?? 'Team 2') ?: 'Team 2', 0, 80);
        $targetGamesCount = in_array($match->getBestOf(), [1, 3, 5], true) ? $match->getBestOf() : 1;

        $validModes = ['normal', 'fearless', 'ironman'];
        $normalizedMode = ($mode !== null && in_array($mode, $validModes, true)) ? $mode : null;

        if ($existing !== null) {
            $changed = false;
            $games = $existing->getGames();
            $hasStartedAnyGame = false;
            foreach ($games as $gItem) {
                if (in_array($gItem['status'] ?? '', ['in_progress', 'completed'], true)) {
                    $hasStartedAnyGame = true;
                    break;
                }
            }

            if (!$hasStartedAnyGame) {
                if ($existing->getTeam1Name() !== $team1Name) {
                    $existing->setTeam1Name($team1Name);
                    $changed = true;
                }
                if ($existing->getTeam2Name() !== $team2Name) {
                    $existing->setTeam2Name($team2Name);
                    $changed = true;
                }
                if ($normalizedMode !== null && $existing->getMode() !== $normalizedMode) {
                    $existing->setMode($normalizedMode);
                    $changed = true;
                }
            }

            if ($existing->getGamesCount() !== $targetGamesCount) {
                $game1 = $games[0] ?? null;
                $g1Blue = is_array($game1) && in_array($game1['blueTeam'] ?? '', ['team1', 'team2'], true)
                    ? $game1['blueTeam']
                    : 'team1';
                $g1Red = $g1Blue === 'team1' ? 'team2' : 'team1';

                if (!$hasStartedAnyGame) {
                    $rebuilt = [];
                    for ($g = 1; $g <= $targetGamesCount; $g++) {
                        if ($g === 1 && is_array($game1)) {
                            $rebuilt[] = $game1;
                        } else {
                            $isEven = ($g % 2 === 0);
                            $blueTeam = $isEven ? $g1Red : $g1Blue;
                            $redTeam = $isEven ? $g1Blue : $g1Red;
                            $rebuilt[] = $this->createEmptyGame($g, $blueTeam, $redTeam, 'waiting_ready');
                        }
                    }
                    $existing->setGames($rebuilt);
                    $existing->setGamesCount($targetGamesCount);
                    $changed = true;
                } elseif ($targetGamesCount > $existing->getGamesCount()) {
                    for ($g = $existing->getGamesCount() + 1; $g <= $targetGamesCount; $g++) {
                        $isEven = ($g % 2 === 0);
                        $blueTeam = $isEven ? $g1Red : $g1Blue;
                        $redTeam = $isEven ? $g1Blue : $g1Red;
                        $games[] = $this->createEmptyGame($g, $blueTeam, $redTeam, 'waiting_ready');
                    }
                    $existing->setGames($games);
                    $existing->setGamesCount($targetGamesCount);
                    if ($existing->getStatus() === 'completed') {
                        $existing->setStatus('in_progress');
                    }
                    $changed = true;
                }
            }

            if ($changed) {
                $existing->touch();
                $this->em->flush();
            }

            return $existing;
        }

        return $this->createSession(
            team1Name: $team1Name,
            team2Name: $team2Name,
            mode: $normalizedMode ?? 'normal',
            pickMode: 'default',
            gamesCount: $targetGamesCount,
            disabledChampions: [],
            creator: $creator,
            tournamentMatch: $match,
        );
    }

    /**
     * Seat the admin (if not seated yet) and attach an automated bot opponent on the opposite team.
     *
     * @return array{session: ChampionDraftSession, seatToken: string}
     */
    public function attachBotOpponent(
        ChampionDraftSession $session,
        User $admin,
        ?string $viewerToken = null,
    ): array {
        $token = ($viewerToken !== null && trim($viewerToken) !== '' && trim($viewerToken) !== self::BOT_SEAT_TOKEN)
            ? trim($viewerToken)
            : bin2hex(random_bytes(16));

        $adminTeam = $this->resolveViewerTeam($session, $token, $admin);
        if ($adminTeam === null) {
            // Prefer team1 if free or already occupied by bot; otherwise take team2
            $team1Free = $session->getTeam1SeatToken() === null
                || $session->getTeam1SeatToken() === self::BOT_SEAT_TOKEN;
            $adminTeam = $team1Free ? 'team1' : 'team2';

            if ($adminTeam === 'team1') {
                $session->setTeam1SeatToken($token);
                $session->setTeam1UserId($admin->getId());
                $session->setTeam1SeatName(mb_substr($admin->getUsername(), 0, 80));
            } else {
                $session->setTeam2SeatToken($token);
                $session->setTeam2UserId($admin->getId());
                $session->setTeam2SeatName(mb_substr($admin->getUsername(), 0, 80));
            }
        } elseif ($adminTeam === 'team1') {
            $session->setTeam1SeatToken($token);
        } else {
            $session->setTeam2SeatToken($token);
        }

        $botTeam = $adminTeam === 'team1' ? 'team2' : 'team1';
        if ($botTeam === 'team1') {
            $session->setTeam1SeatToken(self::BOT_SEAT_TOKEN);
            $session->setTeam1UserId(null);
            $session->setTeam1SeatName('Draft Bot');
        } else {
            $session->setTeam2SeatToken(self::BOT_SEAT_TOKEN);
            $session->setTeam2UserId(null);
            $session->setTeam2SeatName('Draft Bot');
        }

        $this->syncBotLobbyState($session);
        $session->touch();
        $this->em->flush();

        return ['session' => $session, 'seatToken' => $token];
    }

    /**
     * Advance the bot opponent by one action (ready-up or a single ban/pick step) for the given game.
     *
     * @param list<string> $candidateChampions
     */
    public function performBotStep(
        ChampionDraftSession $session,
        int $gameNumber,
        array $candidateChampions = [],
    ): ChampionDraftSession {
        $botTeam = $this->getBotTeam($session);
        if ($botTeam === null) {
            return $session;
        }

        $lobbyChanged = $this->syncBotLobbyState($session);

        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if (($game['status'] ?? '') !== 'in_progress') {
            if ($lobbyChanged) {
                $session->touch();
                $this->em->flush();
            }
            return $session;
        }

        $stepIndex = (int) ($game['stepIndex'] ?? 0);
        $step = self::DRAFT_SEQUENCE[$stepIndex] ?? null;
        if ($step === null) {
            if ($lobbyChanged) {
                $session->touch();
                $this->em->flush();
            }
            return $session;
        }

        $activeSide = $step['side'];
        $activeTeam = $activeSide === 'blue' ? $game['blueTeam'] : $game['redTeam'];
        if ($activeTeam !== $botTeam) {
            if ($lobbyChanged) {
                $session->touch();
                $this->em->flush();
            }
            return $session;
        }

        $unavailable = $this->computeUnavailableChampions($session, $games, $idx);
        $pool = [];
        foreach ($candidateChampions as $cid) {
            if (is_string($cid)) {
                $trimmed = trim($cid);
                if ($trimmed !== '' && $trimmed !== 'none' && !in_array($trimmed, $unavailable, true)) {
                    $pool[] = $trimmed;
                }
            }
        }
        $pool = array_values(array_unique($pool));

        if ($pool === []) {
            foreach (self::FALLBACK_BOT_CHAMPIONS as $cid) {
                if (!in_array($cid, $unavailable, true)) {
                    $pool[] = $cid;
                }
            }
        }

        $chosen = $pool !== []
            ? $pool[random_int(0, count($pool) - 1)]
            : ($step['action'] === 'ban' ? 'none' : 'Aatrox');

        $slot = (int) $step['slot'];
        if ($step['action'] === 'ban') {
            if ($activeSide === 'blue') {
                $game['blueBans'][$slot] = $chosen;
                $game['blueHover'] = null;
            } else {
                $game['redBans'][$slot] = $chosen;
                $game['redHover'] = null;
            }
        } else {
            if ($activeSide === 'blue') {
                $game['bluePicks'][$slot] = $chosen;
                $game['blueHover'] = null;
            } else {
                $game['redPicks'][$slot] = $chosen;
                $game['redHover'] = null;
            }
        }

        $nextStepIndex = $stepIndex + 1;
        $game['stepIndex'] = $nextStepIndex;

        if ($nextStepIndex >= count(self::DRAFT_SEQUENCE)) {
            $game['status'] = 'completed';
            $game['turnStartedAt'] = null;
        } else {
            $game['turnStartedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        }

        $games[$idx] = $game;
        $session->setGames($games);

        $allCompleted = true;
        foreach ($games as $gItem) {
            if (($gItem['status'] ?? '') !== 'completed') {
                $allCompleted = false;
                break;
            }
        }
        if ($allCompleted) {
            $session->setStatus('completed');
        } elseif (($game['status'] ?? '') === 'completed') {
            $this->syncBotLobbyState($session);
        }

        $session->touch();
        $this->em->flush();

        return $session;
    }

    /**
     * @return array{session: ChampionDraftSession, seatToken: ?string}
     */
    public function claimSeat(
        ChampionDraftSession $session,
        string $slot,
        ?string $viewerToken,
        ?User $user,
        ?string $displayName = null,
        bool $canManage = false,
    ): array {
        if (!in_array($slot, ['team1', 'team2', 'spectate'], true)) {
            throw new \RuntimeException('INVALID_SEAT_SLOT');
        }

        $isTournamentSession = $session->getTournamentMatch() !== null;
        if ($slot !== 'spectate') {
            $allowedSlots = $this->getAllowedSeatSlots($session, $user, $canManage);
            if (!in_array($slot, $allowedSlots, true)) {
                throw new \RuntimeException('DRAFTER_SEAT_FORBIDDEN');
            }
        }

        $this->releaseViewerSeat($session, $viewerToken, $user);

        if ($slot === 'spectate') {
            $session->touch();
            $this->em->flush();
            return ['session' => $session, 'seatToken' => $viewerToken];
        }

        $token = ($viewerToken !== null && trim($viewerToken) !== '')
            ? trim($viewerToken)
            : bin2hex(random_bytes(16));

        $resolvedName = trim((string) ($displayName ?? ''));
        if ($resolvedName === '' && $user !== null) {
            $resolvedName = $user->getUsername();
        }
        if ($resolvedName === '') {
            $resolvedName = $slot === 'team1' ? $session->getTeam1Name() : $session->getTeam2Name();
        }
        $resolvedName = mb_substr($resolvedName, 0, 80);

        if ($slot === 'team1') {
            $occupied = $isTournamentSession
                ? ($session->getTeam1UserId() !== null || $session->getTeam1SeatToken() !== null)
                : ($session->getTeam1SeatToken() !== null && $session->getTeam1SeatToken() !== $token);
            if ($occupied && !$canManage) {
                if ($user === null || $session->getTeam1UserId() !== $user->getId()) {
                    throw new \RuntimeException('SEAT_ALREADY_TAKEN');
                }
            }
            $session->setTeam1SeatToken($token);
            $session->setTeam1UserId($user?->getId());
            $session->setTeam1SeatName($resolvedName);
        } else {
            $occupied = $isTournamentSession
                ? ($session->getTeam2UserId() !== null || $session->getTeam2SeatToken() !== null)
                : ($session->getTeam2SeatToken() !== null && $session->getTeam2SeatToken() !== $token);
            if ($occupied && !$canManage) {
                if ($user === null || $session->getTeam2UserId() !== $user->getId()) {
                    throw new \RuntimeException('SEAT_ALREADY_TAKEN');
                }
            }
            $session->setTeam2SeatToken($token);
            $session->setTeam2UserId($user?->getId());
            $session->setTeam2SeatName($resolvedName);
        }

        $session->touch();
        $this->em->flush();

        return ['session' => $session, 'seatToken' => $token];
    }

    public function swapSidesForGame(
        ChampionDraftSession $session,
        int $gameNumber,
        ?string $viewerToken,
        ?User $user,
    ): ChampionDraftSession {
        $myTeam = $this->resolveViewerTeam($session, $viewerToken, $user);
        if ($myTeam === null) {
            throw new \RuntimeException('DRAFTER_SEAT_REQUIRED');
        }

        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if ($idx > 0 && (($games[$idx - 1]['status'] ?? '') !== 'completed')) {
            throw new \RuntimeException('PREVIOUS_GAME_NOT_COMPLETED');
        }

        if (!in_array($game['status'], ['side_select', 'waiting_ready'], true)) {
            throw new \RuntimeException('CANNOT_SWAP_STARTED_GAME');
        }

        if ($game['status'] === 'side_select' && $myTeam !== 'team1') {
            throw new \RuntimeException('ONLY_TEAM1_FIRST_SELECTION');
        }

        $prevBlue = $game['blueTeam'];
        $game['blueTeam'] = $game['redTeam'];
        $game['redTeam'] = $prevBlue;
        $game['blueReady'] = false;
        $game['redReady'] = false;

        $games[$idx] = $game;
        $session->setGames($games);
        $this->syncBotLobbyState($session);
        $session->touch();
        $this->em->flush();

        return $session;
    }

    public function confirmSideSelection(
        ChampionDraftSession $session,
        int $gameNumber,
        string $blueTeam,
        ?string $viewerToken,
        ?User $user,
    ): ChampionDraftSession {
        $myTeam = $this->resolveViewerTeam($session, $viewerToken, $user);
        if ($myTeam !== 'team1') {
            throw new \RuntimeException('ONLY_TEAM1_FIRST_SELECTION');
        }

        if (!in_array($blueTeam, ['team1', 'team2'], true)) {
            throw new \RuntimeException('INVALID_TEAM');
        }

        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if ($idx > 0 && (($games[$idx - 1]['status'] ?? '') !== 'completed')) {
            throw new \RuntimeException('PREVIOUS_GAME_NOT_COMPLETED');
        }

        if ($game['status'] !== 'side_select') {
            throw new \RuntimeException('GAME_NOT_IN_SIDE_SELECT');
        }

        $game['blueTeam'] = $blueTeam;
        $game['redTeam'] = $blueTeam === 'team1' ? 'team2' : 'team1';
        $game['status'] = 'waiting_ready';
        $game['blueReady'] = false;
        $game['redReady'] = false;

        $games[$idx] = $game;
        $session->setGames($games);
        $this->syncBotLobbyState($session);
        $session->touch();
        $this->em->flush();

        return $session;
    }

    public function toggleReady(
        ChampionDraftSession $session,
        int $gameNumber,
        ?string $viewerToken,
        ?User $user,
    ): ChampionDraftSession {
        $myTeam = $this->resolveViewerTeam($session, $viewerToken, $user);
        if ($myTeam === null) {
            throw new \RuntimeException('DRAFTER_SEAT_REQUIRED');
        }

        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if ($idx > 0 && (($games[$idx - 1]['status'] ?? '') !== 'completed')) {
            throw new \RuntimeException('PREVIOUS_GAME_NOT_COMPLETED');
        }

        if ($game['status'] === 'side_select') {
            throw new \RuntimeException('SIDE_SELECTION_REQUIRED');
        }

        if ($game['status'] !== 'waiting_ready') {
            throw new \RuntimeException('GAME_ALREADY_STARTED');
        }

        if ($game['blueTeam'] === $myTeam) {
            $game['blueReady'] = !$game['blueReady'];
        } else {
            $game['redReady'] = !$game['redReady'];
        }

        $botTeam = $this->getBotTeam($session);
        if ($botTeam !== null) {
            if ($game['blueTeam'] === $botTeam) {
                $game['blueReady'] = true;
            } else {
                $game['redReady'] = true;
            }
        }

        if ($game['blueReady'] && $game['redReady']) {
            $game['status'] = 'in_progress';
            $game['stepIndex'] = 0;
            $game['turnStartedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
            $session->setStatus('in_progress');
        }

        $games[$idx] = $game;
        $session->setGames($games);
        $session->touch();
        $this->em->flush();

        return $session;
    }

    public function setHover(
        ChampionDraftSession $session,
        int $gameNumber,
        ?string $championId,
        ?string $viewerToken,
        ?User $user,
    ): ChampionDraftSession {
        $myTeam = $this->resolveViewerTeam($session, $viewerToken, $user);
        if ($myTeam === null) {
            throw new \RuntimeException('DRAFTER_SEAT_REQUIRED');
        }

        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if ($game['status'] !== 'in_progress') {
            return $session;
        }

        $step = self::DRAFT_SEQUENCE[(int) $game['stepIndex']] ?? null;
        if ($step === null) {
            return $session;
        }

        $activeTeam = $step['side'] === 'blue' ? $game['blueTeam'] : $game['redTeam'];
        if ($activeTeam !== $myTeam) {
            throw new \RuntimeException('NOT_YOUR_TURN');
        }

        $cleanChamp = ($championId !== null && trim($championId) !== '') ? trim($championId) : null;
        if ($step['side'] === 'blue') {
            $game['blueHover'] = $cleanChamp;
        } else {
            $game['redHover'] = $cleanChamp;
        }

        $games[$idx] = $game;
        $session->setGames($games);
        $session->touch();
        $this->em->flush();

        return $session;
    }

    public function lockChampion(
        ChampionDraftSession $session,
        int $gameNumber,
        string $championId,
        ?string $viewerToken,
        ?User $user,
        bool $isTimeout = false,
    ): ChampionDraftSession {
        $games = $session->getGames();
        $idx = $this->findGameIndex($games, $gameNumber);
        $game = $games[$idx];

        if ($game['status'] !== 'in_progress') {
            throw new \RuntimeException('GAME_NOT_IN_PROGRESS');
        }

        $stepIndex = (int) $game['stepIndex'];
        $step = self::DRAFT_SEQUENCE[$stepIndex] ?? null;
        if ($step === null) {
            throw new \RuntimeException('GAME_ALREADY_COMPLETED');
        }

        $activeSide = $step['side'];
        $activeTeam = $activeSide === 'blue' ? $game['blueTeam'] : $game['redTeam'];

        if (!$isTimeout) {
            $myTeam = $this->resolveViewerTeam($session, $viewerToken, $user);
            if ($myTeam === null || $myTeam !== $activeTeam) {
                throw new \RuntimeException('NOT_YOUR_TURN');
            }
        } else {
            $startedAtRaw = $game['turnStartedAt'] ?? null;
            if (is_string($startedAtRaw)) {
                $startedAt = new \DateTimeImmutable($startedAtRaw);
                $elapsed = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp() - $startedAt->getTimestamp();
                if ($elapsed < self::TURN_DURATION_SECONDS - 1) {
                    throw new \RuntimeException('TURN_NOT_EXPIRED');
                }
            }
        }

        $cleanChamp = trim($championId);
        if ($cleanChamp === '') {
            if ($step['action'] === 'ban') {
                $cleanChamp = 'none';
            } else {
                throw new \RuntimeException('CHAMPION_REQUIRED');
            }
        }

        if ($step['action'] === 'pick' && $cleanChamp === 'none') {
            throw new \RuntimeException('CANNOT_SKIP_PICK');
        }

        if ($cleanChamp !== 'none') {
            $unavailable = $this->computeUnavailableChampions($session, $games, $idx);
            if (in_array($cleanChamp, $unavailable, true)) {
                throw new \RuntimeException('CHAMPION_UNAVAILABLE');
            }
        }

        $slot = (int) $step['slot'];
        if ($step['action'] === 'ban') {
            if ($activeSide === 'blue') {
                $game['blueBans'][$slot] = $cleanChamp;
                $game['blueHover'] = null;
            } else {
                $game['redBans'][$slot] = $cleanChamp;
                $game['redHover'] = null;
            }
        } else {
            if ($activeSide === 'blue') {
                $game['bluePicks'][$slot] = $cleanChamp;
                $game['blueHover'] = null;
            } else {
                $game['redPicks'][$slot] = $cleanChamp;
                $game['redHover'] = null;
            }
        }

        $nextStepIndex = $stepIndex + 1;
        $game['stepIndex'] = $nextStepIndex;

        if ($nextStepIndex >= count(self::DRAFT_SEQUENCE)) {
            $game['status'] = 'completed';
            $game['turnStartedAt'] = null;
        } else {
            $game['turnStartedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        }

        $games[$idx] = $game;
        $session->setGames($games);

        $allCompleted = true;
        foreach ($games as $gItem) {
            if (($gItem['status'] ?? '') !== 'completed') {
                $allCompleted = false;
                break;
            }
        }
        if ($allCompleted) {
            $session->setStatus('completed');
        } elseif (($game['status'] ?? '') === 'completed') {
            $this->syncBotLobbyState($session);
        }

        $session->touch();
        $this->em->flush();

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSession(
        ChampionDraftSession $session,
        ?string $viewerToken = null,
        ?User $viewerUser = null,
        bool $canManage = false,
    ): array {
        $myTeam = $this->resolveViewerTeam($session, $viewerToken, $viewerUser);
        $allowedSeats = $this->getAllowedSeatSlots($session, $viewerUser, $canManage);
        $botTeam = $this->getBotTeam($session);
        $rawGames = $session->getGames();
        $enrichedGames = [];

        foreach ($rawGames as $idx => $g) {
            $stepIndex = (int) ($g['stepIndex'] ?? 0);
            $step = (($g['status'] ?? '') === 'in_progress')
                ? (self::DRAFT_SEQUENCE[$stepIndex] ?? null)
                : null;

            $currentStep = null;
            if ($step !== null) {
                $currentStep = [
                    'index' => $stepIndex,
                    'side' => $step['side'],
                    'team' => $step['side'] === 'blue' ? $g['blueTeam'] : $g['redTeam'],
                    'action' => $step['action'],
                    'slot' => $step['slot'],
                ];
            }

            $seriesLocked = $this->computeSeriesLockedChampions($session->getMode(), $rawGames, $idx);
            $unavailable = $this->computeUnavailableChampions($session, $rawGames, $idx);

            $enrichedGames[] = [
                ...$g,
                'currentStep' => $currentStep,
                'seriesLockedChampions' => $seriesLocked,
                'unavailableChampions' => $unavailable,
            ];
        }

        $match = $session->getTournamentMatch();

        return [
            'id' => $session->getId(),
            'slug' => $session->getSlug(),
            'team1Name' => $session->getTeam1Name(),
            'team2Name' => $session->getTeam2Name(),
            'mode' => $session->getMode(),
            'pickMode' => $session->getPickMode(),
            'gamesCount' => $session->getGamesCount(),
            'turnDurationSeconds' => self::TURN_DURATION_SECONDS,
            'disabledChampions' => $session->getDisabledChampions(),
            'status' => $session->getStatus(),
            'myTeam' => $myTeam,
            'canManage' => $canManage,
            'allowedSeats' => $allowedSeats,
            'isTournamentRestricted' => $match !== null,
            'botTeam' => $botTeam,
            'hasBot' => $botTeam !== null,
            'seats' => [
                'team1' => [
                    'occupied' => $session->getTeam1SeatToken() !== null || $session->getTeam1UserId() !== null,
                    'name' => $session->getTeam1SeatName(),
                    'isMe' => $myTeam === 'team1',
                    'isBot' => $botTeam === 'team1',
                ],
                'team2' => [
                    'occupied' => $session->getTeam2SeatToken() !== null || $session->getTeam2UserId() !== null,
                    'name' => $session->getTeam2SeatName(),
                    'isMe' => $myTeam === 'team2',
                    'isBot' => $botTeam === 'team2',
                ],
            ],
            'tournamentMatch' => $match !== null ? [
                'id' => $match->getId(),
                'tournamentId' => $match->getTournament()?->getId(),
                'displayOrder' => $match->getDisplayOrder(),
                'roundNumber' => $match->getRoundNumber(),
                'stage' => $match->getStage(),
                'bestOf' => $match->getBestOf(),
            ] : null,
            'games' => $enrichedGames,
            'sequence' => self::DRAFT_SEQUENCE,
            'updatedAt' => $session->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function getBotTeam(ChampionDraftSession $session): ?string
    {
        if ($session->getTeam1SeatToken() === self::BOT_SEAT_TOKEN) {
            return 'team1';
        }
        if ($session->getTeam2SeatToken() === self::BOT_SEAT_TOKEN) {
            return 'team2';
        }
        return null;
    }

    private function syncBotLobbyState(ChampionDraftSession $session): bool
    {
        $botTeam = $this->getBotTeam($session);
        if ($botTeam === null) {
            return false;
        }

        $games = $session->getGames();
        $changed = false;

        foreach ($games as $idx => $g) {
            if ($idx > 0 && (($games[$idx - 1]['status'] ?? '') !== 'completed')) {
                continue;
            }

            if (($g['status'] ?? '') === 'side_select' && $botTeam === 'team1') {
                $g['blueTeam'] = 'team1';
                $g['redTeam'] = 'team2';
                $g['status'] = 'waiting_ready';
                $changed = true;
            }

            if (($g['status'] ?? '') === 'waiting_ready') {
                if ($g['blueTeam'] === $botTeam && !($g['blueReady'] ?? false)) {
                    $g['blueReady'] = true;
                    $changed = true;
                } elseif ($g['redTeam'] === $botTeam && !($g['redReady'] ?? false)) {
                    $g['redReady'] = true;
                    $changed = true;
                }

                if (($g['blueReady'] ?? false) && ($g['redReady'] ?? false)) {
                    $g['status'] = 'in_progress';
                    $g['stepIndex'] = 0;
                    $g['turnStartedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
                    $session->setStatus('in_progress');
                    $changed = true;
                }
            }

            $games[$idx] = $g;
        }

        if ($changed) {
            $session->setGames($games);
        }

        return $changed;
    }

    public function resolveTournamentMemberSlot(TournamentMatch $match, ?User $user): ?string
    {
        $uid = $user?->getId();
        if ($uid === null) {
            return null;
        }

        $teamA = $match->getTeamA();
        $teamB = $match->getTeamB();

        if ($teamA !== null && $teamA->getCaptain()?->getUser()?->getId() === $uid) {
            return 'team1';
        }
        if ($teamB !== null && $teamB->getCaptain()?->getUser()?->getId() === $uid) {
            return 'team2';
        }

        $teams = array_values(array_filter([$teamA, $teamB]));
        if ($teams === []) {
            return null;
        }

        $picks = $this->em->getRepository(DraftPick::class)->findBy(['team' => $teams]);
        foreach ($picks as $pick) {
            if ($pick->getRegistration()?->getUser()?->getId() !== $uid) {
                continue;
            }
            $pickTeamId = $pick->getTeam()?->getId();
            if ($teamA !== null && $pickTeamId === $teamA->getId()) {
                return 'team1';
            }
            if ($teamB !== null && $pickTeamId === $teamB->getId()) {
                return 'team2';
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function getAllowedSeatSlots(
        ChampionDraftSession $session,
        ?User $user,
        bool $canManage = false,
    ): array {
        $match = $session->getTournamentMatch();
        if ($match === null) {
            return ['team1', 'team2'];
        }
        if ($canManage) {
            return ['team1', 'team2'];
        }
        if ($match->getStatus() === 'completed') {
            return [];
        }
        $memberSlot = $this->resolveTournamentMemberSlot($match, $user);
        return $memberSlot !== null ? [$memberSlot] : [];
    }

    public function canViewSession(
        ChampionDraftSession $session,
        ?User $user,
        bool $canManage = false,
    ): bool {
        $match = $session->getTournamentMatch();
        if ($match === null) {
            return true;
        }
        if ($canManage) {
            return true;
        }
        if ($match->getStatus() === 'completed') {
            return true;
        }
        return $this->resolveTournamentMemberSlot($match, $user) !== null;
    }

    public function resolveViewerTeam(
        ChampionDraftSession $session,
        ?string $viewerToken,
        ?User $user,
    ): ?string {
        $uid = $user?->getId();

        if ($session->getTournamentMatch() !== null) {
            if ($uid === null) {
                return null;
            }
            if ($session->getTeam1UserId() === $uid) {
                return 'team1';
            }
            if ($session->getTeam2UserId() === $uid) {
                return 'team2';
            }
            return null;
        }

        $token = ($viewerToken !== null && trim($viewerToken) !== '' && trim($viewerToken) !== self::BOT_SEAT_TOKEN)
            ? trim($viewerToken)
            : null;

        if ($token !== null && $session->getTeam1SeatToken() === $token) {
            return 'team1';
        }
        if ($uid !== null && $session->getTeam1UserId() === $uid) {
            return 'team1';
        }
        if ($token !== null && $session->getTeam2SeatToken() === $token) {
            return 'team2';
        }
        if ($uid !== null && $session->getTeam2UserId() === $uid) {
            return 'team2';
        }

        return null;
    }

    private function releaseViewerSeat(
        ChampionDraftSession $session,
        ?string $viewerToken,
        ?User $user,
    ): void {
        $current = $this->resolveViewerTeam($session, $viewerToken, $user);
        if ($current === 'team1') {
            $session->setTeam1SeatToken(null);
            $session->setTeam1UserId(null);
            $session->setTeam1SeatName(null);
        } elseif ($current === 'team2') {
            $session->setTeam2SeatToken(null);
            $session->setTeam2UserId(null);
            $session->setTeam2SeatName(null);
        }
    }

    /**
     * @param list<array<string, mixed>> $games
     * @return list<string>
     */
    private function computeSeriesLockedChampions(string $mode, array $games, int $currentGameIdx): array
    {
        if (!in_array($mode, ['fearless', 'ironman'], true)) {
            return [];
        }

        $locked = [];
        for ($i = 0; $i < $currentGameIdx; $i++) {
            $prev = $games[$i] ?? null;
            if (!is_array($prev)) {
                continue;
            }
            foreach (['bluePicks', 'redPicks'] as $key) {
                foreach (($prev[$key] ?? []) as $champ) {
                    if (is_string($champ) && $champ !== '' && $champ !== 'none') {
                        $locked[] = $champ;
                    }
                }
            }
            if ($mode === 'ironman') {
                foreach (['blueBans', 'redBans'] as $key) {
                    foreach (($prev[$key] ?? []) as $champ) {
                        if (is_string($champ) && $champ !== '' && $champ !== 'none') {
                            $locked[] = $champ;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($locked));
    }

    /**
     * @param list<array<string, mixed>> $games
     * @return list<string>
     */
    private function computeUnavailableChampions(
        ChampionDraftSession $session,
        array $games,
        int $currentGameIdx,
    ): array {
        $unavailable = [
            ...$session->getDisabledChampions(),
            ...$this->computeSeriesLockedChampions($session->getMode(), $games, $currentGameIdx),
        ];

        $current = $games[$currentGameIdx] ?? [];
        foreach (['blueBans', 'redBans', 'bluePicks', 'redPicks'] as $key) {
            foreach (($current[$key] ?? []) as $champ) {
                if (is_string($champ) && $champ !== '' && $champ !== 'none') {
                    $unavailable[] = $champ;
                }
            }
        }

        return array_values(array_unique($unavailable));
    }

    /**
     * @param list<array<string, mixed>> $games
     */
    private function findGameIndex(array $games, int $gameNumber): int
    {
        foreach ($games as $idx => $g) {
            if ((int) ($g['gameNumber'] ?? 0) === $gameNumber) {
                return $idx;
            }
        }
        throw new \RuntimeException('GAME_NOT_FOUND');
    }

    /**
     * @return array<string, mixed>
     */
    private function createEmptyGame(
        int $gameNumber,
        string $blueTeam,
        string $redTeam,
        string $status,
    ): array {
        return [
            'gameNumber' => $gameNumber,
            'blueTeam' => $blueTeam,
            'redTeam' => $redTeam,
            'status' => $status,
            'blueReady' => false,
            'redReady' => false,
            'stepIndex' => 0,
            'turnStartedAt' => null,
            'blueBans' => [null, null, null, null, null],
            'redBans' => [null, null, null, null, null],
            'bluePicks' => [null, null, null, null, null],
            'redPicks' => [null, null, null, null, null],
            'blueHover' => null,
            'redHover' => null,
        ];
    }

    private function generateUniqueSlug(): string
    {
        $repo = $this->em->getRepository(ChampionDraftSession::class);
        for ($i = 0; $i < 10; $i++) {
            $slug = bin2hex(random_bytes(5));
            if ($repo->findOneBy(['slug' => $slug]) === null) {
                return $slug;
            }
        }
        return bin2hex(random_bytes(8));
    }
}
