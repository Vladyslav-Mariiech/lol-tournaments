<?php

namespace App\Controller;

use App\Entity\AccountAuditLog;
use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Repository\AccountAuditLogRepository;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin')]
#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    private const BOT_PREFIX = 'dev_bot_';

    private const ALLOWED_FORMATS = ['5v5', '1v1'];
    private const ALLOWED_STATUSES = ['registration', 'closed', 'drafting', 'completed', 'cancelled'];
    private const ALLOWED_DRAFT_MODES = ['budget', 'free'];

    #[Route('/overview', name: 'api_admin_overview', methods: ['GET'])]
    public function overview(
        TournamentRepository $tournamentRepository,
        UserRepository $userRepository,
        TournamentRegistrationRepository $registrationRepository,
    ): JsonResponse {
        $tournaments = $tournamentRepository->findAll();
        $users = $userRepository->findAll();

        $activeTournaments = 0;
        foreach ($tournaments as $t) {
            if (in_array($t->getStatus(), ['registration', 'drafting'], true)) {
                $activeTournaments++;
            }
        }

        $realUsers = 0;
        $admins = 0;
        foreach ($users as $u) {
            if (!str_starts_with((string) $u->getDiscordId(), self::BOT_PREFIX)) {
                $realUsers++;
            }
            if (in_array('ROLE_ADMIN', $u->getRoles(), true)) {
                $admins++;
            }
        }

        return $this->json([
            'tournamentsTotal' => count($tournaments),
            'tournamentsActive' => $activeTournaments,
            'usersTotal' => count($users),
            'usersReal' => $realUsers,
            'adminsCount' => $admins,
            'registrationsTotal' => $registrationRepository->count([]),
        ]);
    }

    #[Route('/tournaments', name: 'api_admin_tournaments_list', methods: ['GET'])]
    public function listTournaments(
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
    ): JsonResponse {
        $tournaments = $tournamentRepository->findBy([], ['createdAt' => 'DESC']);
        $draftTeamRepo = $em->getRepository(DraftTeam::class);

        $data = array_map(static function (Tournament $t) use ($registrationRepository, $draftTeamRepo): array {
            return [
                'id' => $t->getId(),
                'name' => $t->getName(),
                'format' => $t->getFormat(),
                'status' => $t->getStatus(),
                'maxTeams' => $t->getMaxTeams(),
                'registeredTeams' => $registrationRepository->count(['tournament' => $t]),
                'draftTeamsCount' => $draftTeamRepo->count(['tournament' => $t]),
                'startDate' => $t->getStartDate()?->format('Y-m-d\TH:i'),
                'startDateDisplay' => $t->getStartDate()?->format('Y-m-d H:i'),
                'draftMode' => $t->getDraftMode(),
                'teamBudget' => $t->getTeamBudget(),
                'createdAt' => $t->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $tournaments);

        return $this->json($data);
    }

    #[Route('/tournaments', name: 'api_admin_tournaments_create', methods: ['POST'])]
    public function createTournament(
        Request $request,
        EntityManagerInterface $em,
        HubInterface $hub,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true) ?? [];

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            return $this->json(['error' => 'Название турнира обязательно'], Response::HTTP_BAD_REQUEST);
        }

        $tournament = new Tournament();
        $tournament->setName($name);

        $applyError = $this->applyTournamentFields($tournament, $payload);
        if ($applyError !== null) {
            return $this->json(['error' => $applyError], Response::HTTP_BAD_REQUEST);
        }

        $em->persist($tournament);
        $this->logAdminAction($em, $currentUser, 'TOURNAMENT_CREATE', [
            'tournamentId' => $tournament->getId(),
            'name' => $tournament->getName(),
            'format' => $tournament->getFormat(),
            'maxTeams' => $tournament->getMaxTeams(),
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events', '/tournaments/events'], [
            'type' => 'tournament_created',
            'tournamentId' => $tournament->getId(),
        ]);

        return $this->json([
            'id' => $tournament->getId(),
            'name' => $tournament->getName(),
            'format' => $tournament->getFormat(),
            'status' => $tournament->getStatus(),
            'maxTeams' => $tournament->getMaxTeams(),
            'startDate' => $tournament->getStartDate()?->format('Y-m-d\TH:i'),
            'draftMode' => $tournament->getDraftMode(),
            'teamBudget' => $tournament->getTeamBudget(),
        ], Response::HTTP_CREATED);
    }

    #[Route('/tournaments/{id}', name: 'api_admin_tournaments_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateTournament(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode($request->getContent(), true) ?? [];

        if (array_key_exists('name', $payload)) {
            $name = trim((string) $payload['name']);
            if ($name === '') {
                return $this->json(['error' => 'Название турнира не может быть пустым'], Response::HTTP_BAD_REQUEST);
            }
            $tournament->setName($name);
        }

        $applyError = $this->applyTournamentFields($tournament, $payload);
        if ($applyError !== null) {
            return $this->json(['error' => $applyError], Response::HTTP_BAD_REQUEST);
        }

        $this->logAdminAction($em, $currentUser, 'TOURNAMENT_UPDATE', [
            'tournamentId' => $tournament->getId(),
            'name' => $tournament->getName(),
            'status' => $tournament->getStatus(),
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events', '/tournaments/events'], [
            'type' => 'tournament_updated',
            'tournamentId' => $tournament->getId(),
        ]);

        return $this->json([
            'id' => $tournament->getId(),
            'name' => $tournament->getName(),
            'format' => $tournament->getFormat(),
            'status' => $tournament->getStatus(),
            'maxTeams' => $tournament->getMaxTeams(),
            'startDate' => $tournament->getStartDate()?->format('Y-m-d\TH:i'),
            'draftMode' => $tournament->getDraftMode(),
            'teamBudget' => $tournament->getTeamBudget(),
        ]);
    }

    #[Route('/tournaments/{id}', name: 'api_admin_tournaments_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deleteTournament(
        int $id,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], Response::HTTP_NOT_FOUND);
        }

        $tournamentName = $tournament->getName();

        foreach ($em->getRepository(DraftPick::class)->findBy(['tournament' => $tournament]) as $pick) {
            $em->remove($pick);
        }
        foreach ($em->getRepository(DraftTeam::class)->findBy(['tournament' => $tournament]) as $team) {
            $em->remove($team);
        }
        foreach ($em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]) as $reg) {
            $em->remove($reg);
        }

        $em->remove($tournament);
        $this->logAdminAction($em, $currentUser, 'TOURNAMENT_DELETE', [
            'tournamentId' => $id,
            'name' => $tournamentName,
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events', '/tournaments/events'], [
            'type' => 'tournament_deleted',
            'tournamentId' => $id,
        ]);

        return $this->json(['deleted' => true]);
    }

    #[Route('/users', name: 'api_admin_users_list', methods: ['GET'])]
    public function listUsers(
        Request $request,
        UserRepository $userRepository,
        TournamentRegistrationRepository $registrationRepository,
    ): JsonResponse {
        $query = mb_strtolower(trim((string) $request->query->get('q', '')));
        $hideBots = $request->query->getBoolean('hideBots', false);

        $users = $userRepository->findBy([], ['createdAt' => 'DESC']);
        $result = [];

        foreach ($users as $u) {
            $isBot = str_starts_with((string) $u->getDiscordId(), self::BOT_PREFIX);
            if ($hideBots && $isBot) {
                continue;
            }

            if ($query !== '') {
                $matchesUser = str_contains(mb_strtolower((string) $u->getUsername()), $query)
                    || str_contains(mb_strtolower((string) $u->getDiscordId()), $query);

                $matchesAccount = false;
                foreach ($u->getRiotLeagueAccounts() as $acc) {
                    if (!$acc->isUnlinked() && str_contains(mb_strtolower((string) $acc->getRiotId()), $query)) {
                        $matchesAccount = true;
                        break;
                    }
                }

                if (!$matchesUser && !$matchesAccount) {
                    continue;
                }
            }

            $accounts = [];
            foreach ($u->getRiotLeagueAccounts() as $acc) {
                if ($acc->isUnlinked()) {
                    continue;
                }
                $accounts[] = [
                    'id' => $acc->getId(),
                    'riotId' => $acc->getRiotId(),
                    'region' => $acc->getRegion(),
                    'lolRank' => $acc->getLolRank(),
                    'isPrimary' => $acc->isPrimary(),
                ];
            }

            $result[] = [
                'id' => $u->getId(),
                'discordId' => $u->getDiscordId(),
                'username' => $u->getUsername(),
                'avatarUrl' => $u->getAvatarUrl(),
                'roles' => $u->getRoles(),
                'isAdmin' => in_array('ROLE_ADMIN', $u->getRoles(), true),
                'isBot' => $isBot,
                'registrationsCount' => $registrationRepository->count(['user' => $u]),
                'accounts' => $accounts,
                'createdAt' => $u->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        return $this->json($result);
    }

    #[Route('/users/{id}/roles', name: 'api_admin_users_roles', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateUserRoles(
        int $id,
        Request $request,
        UserRepository $userRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $targetUser = $userRepository->find($id);
        if (!$targetUser) {
            return $this->json(['error' => 'Пользователь не найден'], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $makeAdmin = (bool) ($payload['isAdmin'] ?? false);

        if (!$makeAdmin && $currentUser && $currentUser->getId() === $targetUser->getId()) {
            return $this->json(['error' => 'Нельзя снять права администратора с самого себя'], Response::HTTP_BAD_REQUEST);
        }

        $roles = array_values(array_filter(
            $targetUser->getRoles(),
            static fn (string $r): bool => $r !== 'ROLE_ADMIN' && $r !== 'ROLE_USER'
        ));

        if ($makeAdmin) {
            $roles[] = 'ROLE_ADMIN';
        }

        $targetUser->setRoles(array_values(array_unique($roles)));

        $this->logAdminAction($em, $currentUser, 'USER_ROLE_CHANGE', [
            'targetUserId' => $targetUser->getId(),
            'targetUsername' => $targetUser->getUsername(),
            'isAdmin' => $makeAdmin,
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events'], [
            'type' => 'user_role_changed',
            'userId' => $targetUser->getId(),
        ]);

        return $this->json([
            'id' => $targetUser->getId(),
            'roles' => $targetUser->getRoles(),
            'isAdmin' => in_array('ROLE_ADMIN', $targetUser->getRoles(), true),
        ]);
    }

    #[Route('/users/{userId}/accounts/{accountId}', name: 'api_admin_user_unlink_account', methods: ['DELETE'], requirements: ['userId' => '\d+', 'accountId' => '\d+'])]
    public function unlinkUserAccount(
        int $userId,
        int $accountId,
        UserRepository $userRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $targetUser = $userRepository->find($userId);
        if (!$targetUser) {
            return $this->json(['error' => 'Пользователь не найден'], Response::HTTP_NOT_FOUND);
        }

        $account = $em->getRepository(UserRiotLeagueAccount::class)->find($accountId);
        if (!$account || $account->getUser()?->getId() !== $targetUser->getId()) {
            return $this->json(['error' => 'Riot-аккаунт не найден'], Response::HTTP_NOT_FOUND);
        }

        $wasPrimary = $account->isPrimary();
        $account->setIsUnlinked(true);
        $account->setIsPrimary(false);

        if ($wasPrimary) {
            foreach ($targetUser->getRiotLeagueAccounts() as $other) {
                if ($other->getId() !== $account->getId() && !$other->isUnlinked()) {
                    $other->setIsPrimary(true);
                    break;
                }
            }
        }

        $this->logAdminAction($em, $currentUser, 'ADMIN_UNLINK_ACCOUNT', [
            'targetUserId' => $targetUser->getId(),
            'targetUsername' => $targetUser->getUsername(),
            'riotId' => $account->getRiotId(),
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events'], [
            'type' => 'user_account_unlinked',
            'userId' => $targetUser->getId(),
        ]);

        return $this->json(['unlinked' => true]);
    }

    #[Route('/audit-logs', name: 'api_admin_audit_logs', methods: ['GET'])]
    public function listAuditLogs(AccountAuditLogRepository $auditLogRepository): JsonResponse
    {
        $logs = $auditLogRepository->findBy([], ['createdAt' => 'DESC'], 100);

        $data = array_map(static function (AccountAuditLog $log): array {
            return [
                'id' => $log->getId(),
                'action' => $log->getAction(),
                'details' => $log->getDetails(),
                'actor' => [
                    'id' => $log->getUser()?->getId(),
                    'username' => $log->getUser()?->getUsername(),
                ],
                'createdAt' => $log->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $logs);

        return $this->json($data);
    }

    private function applyTournamentFields(Tournament $tournament, array $payload): ?string
    {
        if (array_key_exists('format', $payload)) {
            $format = (string) $payload['format'];
            if (!in_array($format, self::ALLOWED_FORMATS, true)) {
                return 'Недопустимый формат турнира';
            }
            $tournament->setFormat($format);
        }

        if (array_key_exists('status', $payload)) {
            $status = (string) $payload['status'];
            if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                return 'Недопустимый статус турнира';
            }
            $tournament->setStatus($status);
        }

        if (array_key_exists('maxTeams', $payload)) {
            $maxTeams = (int) $payload['maxTeams'];
            if ($maxTeams < 2 || $maxTeams > 256) {
                return 'Лимит участников должен быть от 2 до 256';
            }
            $tournament->setMaxTeams($maxTeams);
        }

        if (array_key_exists('startDate', $payload)) {
            $rawDate = $payload['startDate'];
            if ($rawDate === null || $rawDate === '') {
                $tournament->setStartDate(null);
            } else {
                try {
                    $tournament->setStartDate(new \DateTime((string) $rawDate));
                } catch (\Exception) {
                    return 'Некорректный формат даты начала';
                }
            }
        }

        if (array_key_exists('draftMode', $payload)) {
            $draftMode = (string) $payload['draftMode'];
            if (!in_array($draftMode, self::ALLOWED_DRAFT_MODES, true)) {
                return 'Недопустимый режим драфта';
            }
            $tournament->setDraftMode($draftMode);
        }

        if (array_key_exists('teamBudget', $payload)) {
            $budget = $payload['teamBudget'];
            $tournament->setTeamBudget($budget !== null && $budget !== '' ? max(1, (int) $budget) : null);
        }

        return null;
    }

    private function logAdminAction(
        EntityManagerInterface $em,
        ?User $actor,
        string $action,
        array $details = [],
    ): void {
        if (!$actor) {
            return;
        }

        $log = new AccountAuditLog();
        $log->setUser($actor);
        $log->setAction($action);
        $log->setDetails($details);
        $em->persist($log);
    }

    /**
     * @param list<string> $topics
     */
    private function publishEvent(HubInterface $hub, array $topics, array $payload): void
    {
        try {
            $hub->publish(new Update(
                $topics,
                json_encode($payload, JSON_THROW_ON_ERROR),
            ));
        } catch (\Throwable) {
            // Live-уведомление не должно ломать основной запрос
        }
    }
}
