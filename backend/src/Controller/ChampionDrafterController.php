<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ChampionDraftSession;
use App\Entity\TournamentMatch;
use App\Entity\User;
use App\Security\Voter\TournamentVoter;
use App\Service\Drafter\ChampionDrafterService;
use App\Service\TournamentEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ChampionDrafterController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ChampionDrafterService $drafterService,
        private readonly TournamentEventPublisher $eventPublisher,
    ) {}

    #[Route('/api/drafter/sessions', name: 'app_drafter_create', methods: ['POST'])]
    public function create(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true) ?? [];

        try {
            $session = $this->drafterService->createSession(
                team1Name: (string) ($payload['team1Name'] ?? 'Team 1'),
                team2Name: (string) ($payload['team2Name'] ?? 'Team 2'),
                mode: (string) ($payload['mode'] ?? 'normal'),
                pickMode: (string) ($payload['pickMode'] ?? 'default'),
                gamesCount: (int) ($payload['gamesCount'] ?? 1),
                disabledChampions: isset($payload['disabledChampions']) && is_array($payload['disabledChampions'])
                    ? $payload['disabledChampions']
                    : [],
                creator: $user,
            );

            return $this->json($this->drafterService->serializeSession($session, null, $user, $this->canManageSession($session, $user)), 201);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/drafter/sessions/{slug}/bot', name: 'app_drafter_attach_bot', methods: ['POST'])]
    public function attachBot(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        if (!$this->canManageSession($session, $user)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $viewerToken = $this->extractViewerToken($request, $payload);

        $res = $this->drafterService->attachBotOpponent($session, $user, $viewerToken);
        $this->publishUpdate($session, 'drafter_seat_updated');

        return $this->json([
            'seatToken' => $res['seatToken'],
            'session' => $this->drafterService->serializeSession($session, $res['seatToken'], $user, true),
        ]);
    }

    #[Route('/api/drafter/sessions/{slug}/bot-step', name: 'app_drafter_bot_step', methods: ['POST'])]
    public function botStep(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        if (!$this->canManageSession($session, $user)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $gameNumber = (int) ($payload['gameNumber'] ?? 1);
        $candidates = isset($payload['candidateChampions']) && is_array($payload['candidateChampions'])
            ? $payload['candidateChampions']
            : [];
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            $this->drafterService->performBotStep($session, $gameNumber, $candidates);
            $this->publishUpdate($session, 'drafter_step_locked');

            return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, true));
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/bracket/matches/{matchId}/drafter', name: 'app_tournament_match_drafter_get', methods: ['GET'])]
    public function getForTournamentMatch(
        int $id,
        int $matchId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $match = $this->em->getRepository(TournamentMatch::class)->find($matchId);
        if (!$match || $match->getTournament()?->getId() !== $id) {
            return $this->json(['error' => 'MATCH_NOT_FOUND'], 404);
        }

        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy([
            'tournamentMatch' => $match,
        ]);

        if ($session === null) {
            return $this->json(['drafter' => null]);
        }

        $canManage = $this->canManageSession($session, $user);
        if (!$this->drafterService->canViewSession($session, $user, $canManage)) {
            return $this->accessDeniedResponse($session);
        }

        $viewerToken = $this->extractViewerToken($request);

        return $this->json([
            'drafter' => $this->drafterService->serializeSession($session, $viewerToken, $user, $canManage),
        ]);
    }

    #[Route('/api/tournaments/{id}/bracket/matches/{matchId}/drafter', name: 'app_tournament_match_drafter', methods: ['POST'])]
    public function openForTournamentMatch(
        int $id,
        int $matchId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $match = $this->em->getRepository(TournamentMatch::class)->find($matchId);
        if (!$match || $match->getTournament()?->getId() !== $id) {
            return $this->json(['error' => 'MATCH_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageMatch($match, $user);
        $isParticipant = $this->drafterService->resolveTournamentMemberSlot($match, $user) !== null;
        if (!$canManage && !$isParticipant) {
            if ($match->getStatus() === 'completed') {
                $existing = $this->em->getRepository(ChampionDraftSession::class)->findOneBy([
                    'tournamentMatch' => $match,
                ]);
                if ($existing === null) {
                    return $this->json([
                        'error' => 'DRAFTER_SESSION_NOT_FOUND',
                        'code' => 'DRAFTER_SESSION_NOT_FOUND',
                    ], 404);
                }

                $viewerToken = $this->extractViewerToken($request);

                return $this->json($this->drafterService->serializeSession($existing, $viewerToken, $user, false));
            }

            return $this->json([
                'error' => 'DRAFTER_ACCESS_DENIED',
                'code' => 'DRAFTER_ACCESS_DENIED',
                'tournamentId' => $match->getTournament()?->getId(),
            ], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $mode = ($canManage && isset($payload['mode']) && is_string($payload['mode'])) ? $payload['mode'] : null;

        $viewerToken = $this->extractViewerToken($request, $payload);
        $session = $this->drafterService->getOrCreateForMatch($match, $user, $mode);
        $this->publishUpdate($session, 'drafter_synced');

        return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
    }

    #[Route('/api/drafter/sessions/{slug}', name: 'app_drafter_show', methods: ['GET'])]
    public function show(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if (!$this->drafterService->canViewSession($session, $user, $canManage)) {
            return $this->accessDeniedResponse($session);
        }

        $viewerToken = $this->extractViewerToken($request);

        return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
    }

    #[Route('/api/drafter/sessions/{slug}/seat', name: 'app_drafter_seat', methods: ['POST'])]
    public function claimSeat(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if (!$this->drafterService->canViewSession($session, $user, $canManage)) {
            return $this->accessDeniedResponse($session);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $slot = (string) ($payload['slot'] ?? 'spectate');
        $displayName = isset($payload['displayName']) ? (string) $payload['displayName'] : null;
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            $res = $this->drafterService->claimSeat($session, $slot, $viewerToken, $user, $displayName, $canManage);
            $this->publishUpdate($session, 'drafter_seat_updated');

            return $this->json([
                'seatToken' => $res['seatToken'],
                'session' => $this->drafterService->serializeSession($session, $res['seatToken'], $user, $canManage),
            ]);
        } catch (\Throwable $e) {
            $status = $e->getMessage() === 'DRAFTER_SEAT_FORBIDDEN' ? 403 : 400;
            return $this->json(['error' => $e->getMessage()], $status);
        }
    }

    #[Route('/api/drafter/sessions/{slug}/side', name: 'app_drafter_side', methods: ['POST'])]
    public function updateSide(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if ($denied = $this->guardMutationAccess($session, $user, $canManage)) {
            return $denied;
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $gameNumber = (int) ($payload['gameNumber'] ?? 1);
        $action = (string) ($payload['action'] ?? 'swap');
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            if ($action === 'select') {
                $blueTeam = (string) ($payload['blueTeam'] ?? 'team1');
                $this->drafterService->confirmSideSelection($session, $gameNumber, $blueTeam, $viewerToken, $user);
            } else {
                $this->drafterService->swapSidesForGame($session, $gameNumber, $viewerToken, $user);
            }

            $this->publishUpdate($session, 'drafter_side_updated');

            return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/drafter/sessions/{slug}/ready', name: 'app_drafter_ready', methods: ['POST'])]
    public function ready(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if ($denied = $this->guardMutationAccess($session, $user, $canManage)) {
            return $denied;
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $gameNumber = (int) ($payload['gameNumber'] ?? 1);
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            $this->drafterService->toggleReady($session, $gameNumber, $viewerToken, $user);
            $this->publishUpdate($session, 'drafter_ready_updated');

            return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/drafter/sessions/{slug}/hover', name: 'app_drafter_hover', methods: ['POST'])]
    public function hover(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if ($denied = $this->guardMutationAccess($session, $user, $canManage)) {
            return $denied;
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $gameNumber = (int) ($payload['gameNumber'] ?? 1);
        $championId = isset($payload['championId']) ? (string) $payload['championId'] : null;
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            $this->drafterService->setHover($session, $gameNumber, $championId, $viewerToken, $user);
            $this->publishUpdate($session, 'drafter_hover_updated');

            return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/drafter/sessions/{slug}/lock', name: 'app_drafter_lock', methods: ['POST'])]
    public function lock(
        string $slug,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $session = $this->em->getRepository(ChampionDraftSession::class)->findOneBy(['slug' => $slug]);
        if (!$session) {
            return $this->json(['error' => 'DRAFTER_SESSION_NOT_FOUND'], 404);
        }

        $canManage = $this->canManageSession($session, $user);
        if ($denied = $this->guardMutationAccess($session, $user, $canManage)) {
            return $denied;
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $gameNumber = (int) ($payload['gameNumber'] ?? 1);
        $championId = (string) ($payload['championId'] ?? '');
        $isTimeout = (bool) ($payload['isTimeout'] ?? false);
        $viewerToken = $this->extractViewerToken($request, $payload);

        try {
            $this->drafterService->lockChampion($session, $gameNumber, $championId, $viewerToken, $user, $isTimeout);
            $this->publishUpdate($session, 'drafter_step_locked');

            return $this->json($this->drafterService->serializeSession($session, $viewerToken, $user, $canManage));
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    private function canManageMatch(TournamentMatch $match, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }
        $tournament = $match->getTournament();
        return $tournament !== null && $this->isGranted(TournamentVoter::MANAGE, $tournament);
    }

    private function canManageSession(ChampionDraftSession $session, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }
        $match = $session->getTournamentMatch();
        if ($match !== null) {
            $tournament = $match->getTournament();
            return $tournament !== null && $this->isGranted(TournamentVoter::MANAGE, $tournament);
        }
        return $session->getCreatedBy()?->getId() === $user->getId();
    }

    private function accessDeniedResponse(ChampionDraftSession $session): JsonResponse
    {
        $match = $session->getTournamentMatch();
        return $this->json([
            'error' => 'DRAFTER_ACCESS_DENIED',
            'code' => 'DRAFTER_ACCESS_DENIED',
            'tournamentId' => $match?->getTournament()?->getId(),
            'team1Name' => $session->getTeam1Name(),
            'team2Name' => $session->getTeam2Name(),
        ], 403);
    }

    private function guardMutationAccess(ChampionDraftSession $session, ?User $user, bool $canManage): ?JsonResponse
    {
        if (!$this->drafterService->canViewSession($session, $user, $canManage)) {
            return $this->accessDeniedResponse($session);
        }
        $match = $session->getTournamentMatch();
        if (
            $match !== null
            && !$canManage
            && ($match->getStatus() === 'completed' || $this->drafterService->resolveTournamentMemberSlot($match, $user) === null)
        ) {
            return $this->json(['error' => 'DRAFTER_SEAT_FORBIDDEN', 'code' => 'DRAFTER_SEAT_FORBIDDEN'], 403);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractViewerToken(Request $request, array $payload = []): ?string
    {
        $headerToken = $request->headers->get('X-Drafter-Token');
        if ($headerToken !== null && trim($headerToken) !== '') {
            return trim($headerToken);
        }
        if (isset($payload['seatToken']) && is_string($payload['seatToken']) && trim($payload['seatToken']) !== '') {
            return trim($payload['seatToken']);
        }
        $queryToken = $request->query->get('token');
        if (is_string($queryToken) && trim($queryToken) !== '') {
            return trim($queryToken);
        }
        return null;
    }

    private function publishUpdate(ChampionDraftSession $session, string $type): void
    {
        $topics = [sprintf('/drafter/%s', $session->getSlug())];
        $tournamentId = $session->getTournamentMatch()?->getTournament()?->getId();
        if ($tournamentId !== null && in_array($type, ['drafter_synced', 'drafter_step_locked'], true)) {
            $topics[] = sprintf('/tournaments/%d/bracket', $tournamentId);
        }

        $this->eventPublisher->publish(
            $topics,
            [
                'type' => $type,
                'slug' => $session->getSlug(),
            ],
        );
    }
}
