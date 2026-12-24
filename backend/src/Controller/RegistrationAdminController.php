<?php

namespace App\Controller;

use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Service\UserAccountService;
use App\Security\Voter\TournamentVoter;
use App\Service\League\RankTierResolver;
use App\Service\Riot\RiotAccountStatsSyncService;
use App\Service\TournamentEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class RegistrationAdminController extends AbstractController
{
    private const BOT_PREFIX = 'dev_bot_';

    #[Route('/api/admin/registrations/{id}', name: 'app_admin_registration_patch', methods: ['PATCH'])]
    public function updateRegistration(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        RankTierResolver $rankResolver,
    ): JsonResponse {
        $registration = $em->getRepository(TournamentRegistration::class)->find($id);
        if (!$registration) {
            return $this->json(['error' => 'Registration not found'], 404);
        }

        $regTournament = $registration->getTournament();
        if (!$regTournament || !$this->isGranted(TournamentVoter::MANAGE, $regTournament)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];

        if (array_key_exists('lolRank', $payload)) {
            $rank = $payload['lolRank'] !== null ? trim((string) $payload['lolRank']) : null;
            $registration->setLolRank($rank === '' ? null : $rank);

            $regUser = $registration->getUser();
            if ($regUser && str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
                foreach ($regUser->getRiotLeagueAccounts() as $acc) {
                    $acc->setLolRank($rank === '' ? null : $rank);
                }
            }
        }

        if (array_key_exists('isCaptainWilling', $payload)) {
            $registration->setIsCaptainWilling((bool) $payload['isCaptainWilling']);
        }

        if (array_key_exists('checkinStatus', $payload)) {
            $nextStatus = (string) $payload['checkinStatus'];
            if (in_array($nextStatus, ['pending', 'confirmed', 'standby'], true)) {
                $registration->setCheckinStatus($nextStatus);
                if ($nextStatus === 'confirmed') {
                    $registration->setCheckedInAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
                } else {
                    $registration->setCheckedInAt(null);
                }
            }
        }

        if (array_key_exists('customCost', $payload)) {
            $rawCost = $payload['customCost'];
            if ($rawCost === null || $rawCost === '') {
                $registration->setCustomCost(null);
            } else {
                $registration->setCustomCost(max(0, min(999, (int) $rawCost)));
            }
        }

        if (array_key_exists('username', $payload)) {
            $newName = trim((string) $payload['username']);
            $regUser = $registration->getUser();
            if ($regUser && $newName !== '') {
                $regUser->setUsername($newName);
            }
        }

        $tournament = $registration->getTournament();
        $tournamentId = $tournament?->getId();
        $em->flush();
        if ($tournamentId !== null) {
            $eventPublisher->publishTournamentChanged($tournamentId, 'registration_updated');
        }

        return $this->json([
            'id' => $registration->getId(),
            'lolRank' => $registration->getLolRank(),
            'isCaptainWilling' => $registration->isCaptainWilling(),
            'checkinStatus' => $registration->getCheckinStatus(),
            'checkedInAt' => $registration->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
            'customCost' => $registration->getCustomCost(),
            'cost' => $tournament ? $rankResolver->getRegistrationCost($tournament, $registration) : ($registration->getCustomCost() ?? 0),
            'username' => $registration->getUser()?->getUsername(),
        ]);
    }

    #[Route('/api/admin/registrations/{id}', name: 'app_admin_registration_delete', methods: ['DELETE'])]
    public function deleteRegistration(
        int $id,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
    ): JsonResponse {
        $regRepo = $em->getRepository(TournamentRegistration::class);
        $registration = $regRepo->find($id);
        if (!$registration) {
            return $this->json(['error' => 'Registration not found'], 404);
        }

        $regTournament = $registration->getTournament();
        if (!$regTournament || !$this->isGranted(TournamentVoter::MANAGE, $regTournament)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $tournamentId = $registration->getTournament()?->getId();
        $regUser = $registration->getUser();
        $em->remove($registration);

        if ($regUser && str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
            if ($regRepo->count(['user' => $regUser]) <= 1) {
                $em->remove($regUser);
            }
        }

        $em->flush();
        if ($tournamentId !== null) {
            $eventPublisher->publishTournamentChanged($tournamentId, 'registration_deleted');
        }

        return $this->json(['deleted' => true]);
    }

    #[Route('/api/admin/tournaments/{id}/registrations/bulk', name: 'app_admin_registrations_bulk', methods: ['POST'])]
    public function bulkAction(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
    ): JsonResponse {
        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $action = (string) ($payload['action'] ?? '');
        $ids = array_map('intval', (array) ($payload['ids'] ?? []));

        if ($ids === []) {
            return $this->json(['error' => 'No registrations selected'], 400);
        }

        $regRepo = $em->getRepository(TournamentRegistration::class);
        $registrations = $regRepo->findBy([
            'id' => $ids,
            'tournament' => $tournament,
        ]);

        $affected = 0;

        foreach ($registrations as $reg) {
            if ($action === 'delete') {
                $regUser = $reg->getUser();
                $em->remove($reg);
                if ($regUser && str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
                    if ($regRepo->count(['user' => $regUser]) <= 1) {
                        $em->remove($regUser);
                    }
                }
                $affected++;
            } elseif ($action === 'set_captain') {
                $reg->setIsCaptainWilling(true);
                $affected++;
            } elseif ($action === 'unset_captain') {
                $reg->setIsCaptainWilling(false);
                $affected++;
            } elseif ($action === 'reset_cost') {
                $reg->setCustomCost(null);
                $affected++;
            } elseif ($action === 'confirm_checkin') {
                $reg->setCheckinStatus('confirmed');
                if ($reg->getCheckedInAt() === null) {
                    $reg->setCheckedInAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
                }
                $affected++;
            } elseif ($action === 'move_standby') {
                $reg->setCheckinStatus('standby');
                $reg->setCheckedInAt(null);
                $affected++;
            }
        }

        $em->flush();
        if ($affected > 0) {
            $eventPublisher->publishTournamentChanged($id, 'registrations_bulk_updated');
        }

        return $this->json([
            'affected' => $affected,
            'action' => $action,
        ]);
    }

    #[Route('/api/admin/tournaments/{id}/sync-riot', name: 'app_admin_tournament_sync_riot', methods: ['POST'])]
    public function syncRiotStats(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        RiotAccountStatsSyncService $syncService,
        TournamentEventPublisher $eventPublisher,
    ): JsonResponse {
        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $ids = array_values(array_filter(array_map('intval', (array) ($payload['ids'] ?? []))));

        $regRepo = $em->getRepository(TournamentRegistration::class);
        $criteria = ['tournament' => $tournament];
        if ($ids !== []) {
            $criteria['id'] = $ids;
        }

        $registrations = $regRepo->findBy($criteria, ['id' => 'ASC']);

        $synced = 0;
        $skipped = 0;

        foreach ($registrations as $reg) {
            $regUser = $reg->getUser();
            if (!$regUser || str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
                $skipped++;
                continue;
            }

            $targetAcc = null;
            $regRiotId = $reg->getRiotId();
            if ($regRiotId !== null) {
                foreach ($regUser->getRiotLeagueAccounts() as $acc) {
                    if (!$acc->isUnlinked() && strcasecmp($acc->getRiotId(), $regRiotId) === 0) {
                        $targetAcc = $acc;
                        break;
                    }
                }
            }
            $targetAcc ??= $regUser->getPrimaryRiotLeagueAccount();

            if (!$targetAcc || $targetAcc->getId() === null) {
                $skipped++;
                continue;
            }

            try {
                $syncService->syncAccountById($targetAcc->getId());
                $em->refresh($targetAcc);
                $freshRank = $targetAcc->getLolRank();
                if ($freshRank !== null && trim($freshRank) !== '') {
                    $reg->setLolRank($freshRank);
                }
                $synced++;
            } catch (\Throwable) {
                $skipped++;
            }
        }

        $em->flush();
        if ($synced > 0) {
            $eventPublisher->publishTournamentChanged($id, 'registrations_synced');
        }

        return $this->json([
            'synced' => $synced,
            'skipped' => $skipped,
        ]);
    }


    #[Route('/api/admin/tournaments/{id}/unlink-conflict-account', name: 'app_admin_tournament_unlink_conflict', methods: ['POST'])]
    public function unlinkConflictAccount(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        UserAccountService $userAccountService,
        TournamentEventPublisher $eventPublisher,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $accountId = (int) ($payload['accountId'] ?? 0);
        $removeRegId = isset($payload['removeRegistrationId']) ? (int) $payload['removeRegistrationId'] : null;

        if ($accountId <= 0) {
            return $this->json(['error' => 'accountId is required'], 400);
        }

        $account = $em->getRepository(UserRiotLeagueAccount::class)->find($accountId);
        if (!$account) {
            return $this->json(['error' => 'Account not found'], 404);
        }

        // Проверяем, что спорный Riot ID действительно фигурирует в заявках этого турнира
        $regRepo = $em->getRepository(TournamentRegistration::class);
        $tournamentRegs = $regRepo->findBy(['tournament' => $tournament]);
        $targetNorm = mb_strtolower(trim($account->getRiotId()));
        $isInTournament = false;
        foreach ($tournamentRegs as $r) {
            if (mb_strtolower(trim((string) $r->getRiotId())) === $targetNorm) {
                $isInTournament = true;
                break;
            }
        }

        if (!$isInTournament && !$this->isGranted('ROLE_ADMIN')) {
            return $this->json(['error' => 'Account is not involved in this tournament'], 403);
        }

        $userAccountService->forceUnlinkByAdmin($account, $user, $id);

        if ($removeRegId !== null && $removeRegId > 0) {
            $otherReg = $regRepo->find($removeRegId);
            if ($otherReg && $otherReg->getTournament()?->getId() === $id) {
                $em->remove($otherReg);
                $em->flush();
            }
        }

        $eventPublisher->publishTournamentChanged($id, 'account_conflict_resolved');

        return $this->json(['unlinked' => true]);
    }
}
