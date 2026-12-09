<?php

namespace App\Controller;

use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Service\League\RankTierResolver;
use App\Service\Riot\RiotAccountStatsSyncService;
use App\Service\UserAccountService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/user')]
class UserController extends AbstractController
{
    #[Route('/accounts', name: 'api_user_accounts', methods: ['GET'])]
    public function getAccounts(
        RankTierResolver $rankResolver,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $accounts = array_map(static function (UserRiotLeagueAccount $acc) use ($rankResolver): array {
            return [
                'id' => $acc->getId(),
                'puuid' => $acc->getPuuid(),
                'riotId' => $acc->getRiotId(),
                'gameName' => $acc->getGameName(),
                'tagLine' => $acc->getTagLine(),
                'region' => $acc->getRegion(),
                'lolRank' => $acc->getLolRank(),
                'tierSlug' => $rankResolver->getTierSlug($acc->getLolRank()),
                'isPrimary' => $acc->isPrimary(),
                'isUnlinked' => $acc->isUnlinked(),
                'createdAt' => $acc->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $user->getRiotLeagueAccounts()->toArray());

        return $this->json([
            'accounts' => array_values($accounts),
        ]);
    }

    #[Route('/accounts/link', name: 'api_user_accounts_link', methods: ['POST'])]
    public function linkAccount(
        Request $request,
        UserAccountService $accountService,
        RankTierResolver $rankResolver,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $riotId = trim((string) ($payload['riotId'] ?? ''));
        $region = trim((string) ($payload['region'] ?? 'euw1'));
        $makePrimary = (bool) ($payload['isPrimary'] ?? false);

        if ($riotId === '') {
            return $this->json(['error' => 'Укажите ваш Riot ID (например, Name#TAG)'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $account = $accountService->linkAccount($user, $riotId, $region, $makePrimary);

            if ($account->getId() !== null && ($statsSyncService === null || !$statsSyncService->hasPopulatedStats($account->getStatsJson()))) {
                try {
                    $statsSyncService?->syncAccountById($account->getId());
                } catch (\Throwable) {
                    // Не блокируем привязку аккаунта при временной недоступности Riot API
                }
            }

            return $this->json([
                'message' => 'Аккаунт успешно привязан',
                'account' => [
                    'id' => $account->getId(),
                    'riotId' => $account->getRiotId(),
                    'region' => $account->getRegion(),
                    'lolRank' => $account->getLolRank(),
                    'tierSlug' => $rankResolver->getTierSlug($account->getLolRank()),
                    'isPrimary' => $account->isPrimary(),
                ],
            ], Response::HTTP_CREATED);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/accounts/{id}/unlink', name: 'api_user_accounts_unlink', methods: ['POST'])]
    public function unlinkAccount(
        int $id,
        UserAccountService $accountService,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $accountService->unlinkAccount($user, $id);
            return $this->json(['message' => 'Аккаунт успешно отвязан']);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/accounts/{id}/primary', name: 'api_user_accounts_primary', methods: ['POST'])]
    public function setPrimary(
        int $id,
        UserAccountService $accountService,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $accountService->setPrimaryAccount($user, $id);
            return $this->json(['message' => 'Основной аккаунт обновлен']);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }
}
