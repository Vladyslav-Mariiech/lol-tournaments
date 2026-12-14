<?php

namespace App\Controller;

use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\User;
use App\Security\Voter\TournamentVoter;
use App\Service\DraftService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class DraftController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DraftService $draftService,
        private readonly ?HubInterface $hub = null,
    ) {}

    #[Route('/api/tournaments/{id}/draft', name: 'app_tournament_draft_state', methods: ['GET'])]
    public function getState(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        $state = $this->draftService->buildState($tournament);
        $state['canManage'] = $user !== null && $this->isGranted(TournamentVoter::MANAGE, $tournament);

        return $this->json($state);
    }

    #[Route('/api/tournaments/{id}/draft/init', name: 'app_tournament_draft_init', methods: ['POST'])]
    public function initDraft(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Требуются права организатора турнира'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $teamCount = (int) ($payload['teamCount'] ?? 4);
        $draftMode = (string) ($payload['draftMode'] ?? 'budget');
        $teamBudget = (int) ($payload['teamBudget'] ?? 30);
        $rankCosts = isset($payload['rankCosts']) && is_array($payload['rankCosts']) ? $payload['rankCosts'] : null;

        try {
            $this->draftService->initializeDraft($tournament, $teamCount, $draftMode, $teamBudget, $rankCosts);
            $nextState = $this->draftService->buildState($tournament);
            $this->safePublishState($tournament->getId(), $nextState);
            return $this->json($nextState);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/draft/pick', name: 'app_tournament_draft_pick', methods: ['POST'])]
    public function pickPlayer(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходима авторизация'], 401);
        }

        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        $state = $this->draftService->buildState($tournament);
        $activeCaptainUserId = $state['currentPick']['captainUserId'] ?? null;

        // Пикать может админ или капитан текущей команды
        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament) && $user->getId() !== $activeCaptainUserId) {
            return $this->json(['error' => 'Сейчас очередь другого капитана'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $registrationId = (int) ($payload['registrationId'] ?? 0);
        $targetRole = isset($payload['role']) && is_string($payload['role']) ? $payload['role'] : null;

        try {
            $this->draftService->makePick($tournament, $registrationId, $targetRole);
            $nextState = $this->draftService->buildState($tournament);
            $this->safePublishState($tournament->getId(), $nextState);
            return $this->json($nextState);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/draft/teams/{teamId}/assign-role', name: 'app_tournament_draft_assign_role', methods: ['POST'])]
    public function assignRole(
        int $id,
        int $teamId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходима авторизация'], 401);
        }

        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        /** @var DraftTeam|null $team */
        $team = $this->em->getRepository(DraftTeam::class)->find($teamId);
        if (!$team || $team->getTournament()?->getId() !== $tournament->getId()) {
            return $this->json(['error' => 'Команда не найдена'], 404);
        }

        $isAdmin = $this->isGranted(TournamentVoter::MANAGE, $tournament);
        $isTeamCaptain = $team->getCaptain()?->getUser()?->getId() === $user->getId();

        if (!$isAdmin && !$isTeamCaptain) {
            return $this->json(['error' => 'Менять роли могут только капитан этой команды или администратор'], 403);
        }

        if (!$isAdmin && !in_array($tournament->getStatus(), ['draft', 'active'], true)) {
            return $this->json(['error' => 'Изменение ролей доступно только во время и после драфта'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $registrationId = (int) ($payload['registrationId'] ?? 0);
        $role = (string) ($payload['role'] ?? '');

        try {
            $this->draftService->assignMemberRole($tournament, $teamId, $registrationId, $role);
            $nextState = $this->draftService->buildState($tournament);
            $this->safePublishState($tournament->getId(), $nextState);
            return $this->json($nextState);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/draft/auto-pick', name: 'app_tournament_draft_autopick', methods: ['POST'])]
    public function autoPick(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Требуются права организатора турнира'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $completeAll = (bool) ($payload['completeAll'] ?? false);

        $this->draftService->autoPick($tournament, $completeAll);
        $nextState = $this->draftService->buildState($tournament);
        $this->safePublishState($tournament->getId(), $nextState);
        return $this->json($nextState);
    }

    #[Route('/api/tournaments/{id}/draft/reset', name: 'app_tournament_draft_reset', methods: ['DELETE'])]
    public function resetDraft(
        int $id,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Требуются права организатора турнира'], 403);
        }

        $this->draftService->resetDraft($tournament);
        $nextState = $this->draftService->buildState($tournament);
        $this->safePublishState($tournament->getId(), $nextState);
        return $this->json($nextState);
    }


    private function safePublishState(?int $tournamentId, array $state): void
    {
        if ($this->hub === null || $tournamentId === null) {
            return;
        }
        try {
            $this->publishState($this->hub, $tournamentId, $state);
        } catch (\Throwable) {
            // Не блокируем HTTP-ответ, если брокер Mercure временно недоступен
        }
    }

    private function publishState(HubInterface $hub, int $tournamentId, array $state): void
    {
        $hub->publish(new Update(
            sprintf('/tournaments/%d/draft', $tournamentId),
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        ));
    }
}
