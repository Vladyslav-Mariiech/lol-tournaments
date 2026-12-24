<?php

namespace App\Controller;

use App\Entity\AccountAuditLog;
use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Exception\ApiException;
use App\Repository\AccountAuditLogRepository;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Repository\UserRepository;
use App\Security\Voter\TournamentVoter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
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
        $organizers = 0;
        foreach ($users as $u) {
            if (!str_starts_with((string) $u->getDiscordId(), self::BOT_PREFIX)) {
                $realUsers++;
            }
            $primaryRole = $this->resolvePrimaryRole($u);
            if (in_array($primaryRole, ['ROLE_ADMIN', 'ROLE_OWNER'], true)) {
                $admins++;
            } elseif ($primaryRole === 'ROLE_ORGANIZER') {
                $organizers++;
            }
        }

        return $this->json([
            'tournamentsTotal' => count($tournaments),
            'tournamentsActive' => $activeTournaments,
            'usersTotal' => count($users),
            'usersReal' => $realUsers,
            'adminsCount' => $admins,
            'organizersCount' => $organizers,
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

        $data = array_map(fn (Tournament $t): array => $this->serializeTournament(
            $t,
            $registrationRepository->count(['tournament' => $t]),
            $draftTeamRepo->count(['tournament' => $t]),
        ), $tournaments);

        return $this->json($data);
    }

    #[Route('/tournaments', name: 'api_admin_tournaments_create', methods: ['POST'])]
    public function createTournament(
        Request $request,
        EntityManagerInterface $em,
        HubInterface $hub,
        LoggerInterface $logger,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json([
                'code' => 'INVALID_JSON_PAYLOAD',
                'error' => 'Invalid JSON request body',
            ], Response::HTTP_BAD_REQUEST);
        }

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            return $this->json([
                'code' => 'TOURNAMENT_NAME_REQUIRED',
                'error' => 'Tournament name is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $tournament = new Tournament();
            $tournament->setCreatedBy($currentUser);
            $tournament->setName($name);
            $this->applyTournamentFields($tournament, $payload);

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

            return $this->json($this->serializeTournament($tournament), Response::HTTP_CREATED);
        } catch (ApiException $e) {
            return $this->json([
                'code' => $e->getErrorCode(),
                'error' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $e) {
            $logger->error('Admin failed to create tournament', [
                'adminUserId' => $currentUser?->getId(),
                'name' => $name,
                'exception' => $e,
            ]);

            return $this->json([
                'code' => 'TOURNAMENT_CREATE_FAILED',
                'error' => 'Failed to create tournament',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/tournaments/{id}', name: 'api_admin_tournaments_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateTournament(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        LoggerInterface $logger,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json([
                'code' => 'TOURNAMENT_NOT_FOUND',
                'error' => 'Tournament not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json([
                'code' => 'INVALID_JSON_PAYLOAD',
                'error' => 'Invalid JSON request body',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            if (array_key_exists('name', $payload)) {
                $name = trim((string) $payload['name']);
                if ($name === '') {
                    return $this->json([
                        'code' => 'TOURNAMENT_NAME_REQUIRED',
                        'error' => 'Tournament name cannot be empty',
                    ], Response::HTTP_BAD_REQUEST);
                }
                $tournament->setName($name);
            }

            $this->applyTournamentFields($tournament, $payload);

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

            return $this->json($this->serializeTournament($tournament));
        } catch (ApiException $e) {
            return $this->json([
                'code' => $e->getErrorCode(),
                'error' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $e) {
            $logger->error('Admin failed to update tournament', [
                'adminUserId' => $currentUser?->getId(),
                'tournamentId' => $id,
                'exception' => $e,
            ]);

            return $this->json([
                'code' => 'TOURNAMENT_UPDATE_FAILED',
                'error' => 'Failed to update tournament',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/tournaments/{id}', name: 'api_admin_tournaments_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deleteTournament(
        int $id,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        HubInterface $hub,
        LoggerInterface $logger,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json([
                'code' => 'TOURNAMENT_NOT_FOUND',
                'error' => 'Tournament not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!$this->isGranted(TournamentVoter::DELETE, $tournament)) {
            return $this->json([
                'code' => 'TOURNAMENT_DELETE_FORBIDDEN',
                'error' => 'Only tournament creator or owner can delete this tournament',
            ], Response::HTTP_FORBIDDEN);
        }

        $tournamentName = $tournament->getName();

        try {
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
        } catch (\Throwable $e) {
            $logger->error('Admin failed to delete tournament', [
                'adminUserId' => $currentUser?->getId(),
                'tournamentId' => $id,
                'exception' => $e,
            ]);

            return $this->json([
                'code' => 'TOURNAMENT_DELETE_FAILED',
                'error' => 'Failed to delete tournament',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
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

            $primaryRole = $this->resolvePrimaryRole($u);
            $result[] = [
                'id' => $u->getId(),
                'discordId' => $u->getDiscordId(),
                'discordUsername' => $u->getDiscordUsername() ?? $u->getUsername(),
                'username' => $u->getUsername(),
                'avatarUrl' => $u->getAvatarUrl(),
                'roles' => $u->getRoles(),
                'primaryRole' => $primaryRole,
                'isOwner' => $primaryRole === 'ROLE_OWNER',
                'isAdmin' => in_array($primaryRole, ['ROLE_ADMIN', 'ROLE_OWNER'], true),
                'isOrganizer' => in_array($primaryRole, ['ROLE_ORGANIZER', 'ROLE_ADMIN', 'ROLE_OWNER'], true),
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
            return $this->json([
                'code' => 'USER_NOT_FOUND',
                'error' => 'User not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $previousRole = $this->resolvePrimaryRole($targetUser);
        if ($previousRole === 'ROLE_OWNER') {
            return $this->json([
                'code' => 'OWNER_ROLE_IMMUTABLE',
                'error' => 'Owner role cannot be modified',
            ], Response::HTTP_FORBIDDEN);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        if (array_key_exists('role', $payload)) {
            $targetRole = strtoupper(trim((string) $payload['role']));
        } else {
            $targetRole = !empty($payload['isAdmin']) ? 'ROLE_ADMIN' : 'ROLE_USER';
        }

        $allowedAssignableRoles = ['ROLE_USER', 'ROLE_ORGANIZER', 'ROLE_ADMIN'];
        if (!in_array($targetRole, $allowedAssignableRoles, true)) {
            return $this->json([
                'code' => 'INVALID_ROLE',
                'error' => 'Invalid role value',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (($targetRole === 'ROLE_ADMIN' || $previousRole === 'ROLE_ADMIN') && !$this->isGranted('ROLE_OWNER')) {
            return $this->json([
                'code' => 'OWNER_REQUIRED_FOR_ADMIN_ROLE',
                'error' => 'Only the site owner can grant or revoke ROLE_ADMIN',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($currentUser && $currentUser->getId() === $targetUser->getId() && $targetRole !== $previousRole) {
            return $this->json([
                'code' => 'SELF_ROLE_CHANGE_FORBIDDEN',
                'error' => 'Cannot modify your own role',
            ], Response::HTTP_BAD_REQUEST);
        }

        $managedRoles = ['ROLE_USER', 'ROLE_ORGANIZER', 'ROLE_ADMIN'];
        $roles = array_values(array_filter(
            $targetUser->getRoles(),
            static fn (string $r): bool => !in_array($r, $managedRoles, true)
        ));

        if ($targetRole !== 'ROLE_USER') {
            $roles[] = $targetRole;
        }

        $targetUser->setRoles(array_values(array_unique($roles)));
        $newPrimaryRole = $this->resolvePrimaryRole($targetUser);

        $this->logAdminAction($em, $currentUser, 'USER_ROLE_CHANGE', [
            'targetUserId' => $targetUser->getId(),
            'targetUsername' => $targetUser->getUsername(),
            'previousRole' => $previousRole,
            'role' => $newPrimaryRole,
        ]);
        $em->flush();

        $this->publishEvent($hub, ['/admin/events'], [
            'type' => 'user_role_changed',
            'userId' => $targetUser->getId(),
        ]);

        return $this->json([
            'id' => $targetUser->getId(),
            'roles' => $targetUser->getRoles(),
            'primaryRole' => $newPrimaryRole,
            'isOwner' => $newPrimaryRole === 'ROLE_OWNER',
            'isAdmin' => in_array($newPrimaryRole, ['ROLE_ADMIN', 'ROLE_OWNER'], true),
            'isOrganizer' => in_array($newPrimaryRole, ['ROLE_ORGANIZER', 'ROLE_ADMIN', 'ROLE_OWNER'], true),
        ]);
    }

    private function resolvePrimaryRole(User $user): string
    {
        $roles = $user->getRoles();
        if (in_array('ROLE_OWNER', $roles, true)) {
            return 'ROLE_OWNER';
        }
        if (in_array('ROLE_ADMIN', $roles, true)) {
            return 'ROLE_ADMIN';
        }
        if (in_array('ROLE_ORGANIZER', $roles, true)) {
            return 'ROLE_ORGANIZER';
        }

        return 'ROLE_USER';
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
            return $this->json([
                'code' => 'USER_NOT_FOUND',
                'error' => 'User not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $account = $em->getRepository(UserRiotLeagueAccount::class)->find($accountId);
        if (!$account || $account->getUser()?->getId() !== $targetUser->getId()) {
            return $this->json([
                'code' => 'RIOT_ACCOUNT_NOT_FOUND',
                'error' => 'Riot account not found',
            ], Response::HTTP_NOT_FOUND);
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

    private function applyTournamentFields(Tournament $tournament, array $payload): void
    {
        if (array_key_exists('format', $payload)) {
            $format = (string) $payload['format'];
            if (!in_array($format, self::ALLOWED_FORMATS, true)) {
                throw new ApiException('INVALID_TOURNAMENT_FORMAT', 'Invalid tournament format');
            }
            $tournament->setFormat($format);
        }

        if (array_key_exists('status', $payload)) {
            $status = (string) $payload['status'];
            if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                throw new ApiException('INVALID_TOURNAMENT_STATUS', 'Invalid tournament status');
            }
            $tournament->setStatus($status);
        }

        if (array_key_exists('maxTeams', $payload)) {
            $maxTeams = (int) $payload['maxTeams'];
            if ($maxTeams < 2 || $maxTeams > 256) {
                throw new ApiException('INVALID_MAX_TEAMS', 'Team count must be between 2 and 256');
            }
            $tournament->setMaxTeams($maxTeams);
        }

        if (array_key_exists('ratingAdjustmentDate', $payload)) {
            $tournament->setRatingAdjustmentDate($this->parseDateField($payload['ratingAdjustmentDate'], 'ratingAdjustmentDate'));
        }

        if (array_key_exists('draftDate', $payload)) {
            $tournament->setDraftDate($this->parseDateField($payload['draftDate'], 'draftDate'));
        }

        if (array_key_exists('startDate', $payload)) {
            $tournament->setStartDate($this->parseDateField($payload['startDate'], 'startDate'));
        }

        if (array_key_exists('draftMode', $payload)) {
            $draftMode = (string) $payload['draftMode'];
            if (!in_array($draftMode, self::ALLOWED_DRAFT_MODES, true)) {
                throw new ApiException('INVALID_DRAFT_MODE', 'Invalid draft mode');
            }
            $tournament->setDraftMode($draftMode);
        }

        if (array_key_exists('teamBudget', $payload)) {
            $budget = $payload['teamBudget'];
            $tournament->setTeamBudget($budget !== null && $budget !== '' ? max(1, (int) $budget) : null);
        }

        if (array_key_exists('bannerUrl', $payload)) {
            $rawBanner = $payload['bannerUrl'];
            if ($rawBanner === null || trim((string) $rawBanner) === '') {
                $tournament->setBannerUrl(null);
            } else {
                $tournament->setBannerUrl(mb_substr(trim((string) $rawBanner), 0, 512));
            }
        }

        if (array_key_exists('rules', $payload)) {
            $rawRules = $payload['rules'];
            if ($rawRules === null) {
                $tournament->setRules(null);
            } elseif (is_array($rawRules)) {
                $ru = isset($rawRules['ru']) && is_string($rawRules['ru']) ? trim($rawRules['ru']) : '';
                $en = isset($rawRules['en']) && is_string($rawRules['en']) ? trim($rawRules['en']) : '';
                $tournament->setRules(($ru !== '' || $en !== '') ? [
                    'ru' => $ru !== '' ? $ru : null,
                    'en' => $en !== '' ? $en : null,
                ] : null);
            }
        }
    }

    private function parseDateField(mixed $rawValue, string $field): ?\DateTime
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        if (!is_string($rawValue)) {
            throw new ApiException('INVALID_DATE_FORMAT', sprintf('Invalid date format for "%s"', $field));
        }

        try {
            return new \DateTime($rawValue);
        } catch (\Throwable) {
            throw new ApiException('INVALID_DATE_FORMAT', sprintf('Invalid date format for "%s"', $field));
        }
    }

    private function serializeTournament(
        Tournament $t,
        int $registeredTeams = 0,
        int $draftTeamsCount = 0,
    ): array {
        return [
            'id' => $t->getId(),
            'name' => $t->getName(),
            'format' => $t->getFormat(),
            'status' => $t->getStatus(),
            'maxTeams' => $t->getMaxTeams(),
            'registeredTeams' => $registeredTeams,
            'draftTeamsCount' => $draftTeamsCount,
            'ratingAdjustmentDate' => $t->getRatingAdjustmentDate()?->format('Y-m-d\TH:i'),
            'draftDate' => $t->getDraftDate()?->format('Y-m-d\TH:i'),
            'startDate' => $t->getStartDate()?->format('Y-m-d\TH:i'),
            'startDateDisplay' => $t->getStartDate()?->format('Y-m-d H:i'),
            'draftMode' => $t->getDraftMode(),
            'teamBudget' => $t->getTeamBudget(),
            'bannerUrl' => $t->getBannerUrl(),
            'rules' => $t->getRules(),
            'createdAt' => $t->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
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
            // Live notification failure must not break the primary request
        }
    }
}
