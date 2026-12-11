<?php

namespace App\Service;

use App\Entity\AccountAuditLog;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Repository\UserRiotLeagueAccountRepository;
use App\Service\Tournament\RegistrationSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class UserAccountService
{
    public function __construct(
        private readonly RiotApiService $riotApiService,
        private readonly UserRiotLeagueAccountRepository $accountRepository,
        private readonly RegistrationSyncService $registrationSyncService,
        private readonly EntityManagerInterface $em,
    ) {}

    public function linkAccount(User $user, string $riotId, string $region, bool $makePrimary = false): UserRiotLeagueAccount
    {
        $riotData = $this->riotApiService->getPlayerData($riotId, $region);
        if (!$riotData) {
            throw new BadRequestHttpException('Игрок с таким Riot ID не найден на указанном сервере');
        }

        $puuid = $riotData['puuid'];

        $existing = $this->accountRepository->findOneBy([
            'puuid' => $puuid,
            'isUnlinked' => false,
        ]);

        if ($existing) {
            if ($existing->getUser()?->getId() === $user->getId()) {
                throw new BadRequestHttpException('Этот аккаунт уже привязан к вашему профилю');
            }
            throw new BadRequestHttpException('Этот Riot ID уже привязан к другому пользователю');
        }

        $hasActiveAccounts = $user->getPrimaryRiotLeagueAccount() !== null;
        $shouldBePrimary = !$hasActiveAccounts || $makePrimary;

        if ($shouldBePrimary) {
            foreach ($user->getRiotLeagueAccounts() as $acc) {
                $acc->setIsPrimary(false);
            }
        }

        $account = new UserRiotLeagueAccount();
        $account->setUser($user);
        $account->setPuuid($puuid);
        $account->setGameName($riotData['gameName']);
        $account->setTagLine($riotData['tagLine']);
        $account->setRegion($riotData['foundRegion'] ?? $region);
        $account->setLolRank($riotData['rankDisplay']);
        $account->setIsPrimary($shouldBePrimary);

        $user->addRiotLeagueAccount($account);
        $this->em->persist($account);

        $this->logAction($user, 'LINK', [
            'puuid' => $puuid,
            'riotId' => $account->getRiotId(),
            'region' => $account->getRegion(),
            'rank' => $account->getLolRank(),
            'isPrimary' => $shouldBePrimary,
        ]);

        $this->em->flush();
        $this->registrationSyncService->syncUserOpenRegistrations($user);

        return $account;
    }

    public function unlinkAccount(User $user, int $accountId): void
    {
        $account = $this->accountRepository->find($accountId);

        if (!$account || $account->getUser()?->getId() !== $user->getId()) {
            throw new BadRequestHttpException('Аккаунт не найден');
        }

        if ($account->isUnlinked()) {
            throw new BadRequestHttpException('Аккаунт уже отвязан');
        }

        $account->setIsUnlinked(true);
        $wasPrimary = $account->isPrimary();
        $account->setIsPrimary(false);

        if ($wasPrimary) {
            foreach ($user->getRiotLeagueAccounts() as $remaining) {
                if (!$remaining->isUnlinked() && $remaining->getId() !== $account->getId()) {
                    $remaining->setIsPrimary(true);
                    break;
                }
            }
        }

        $this->logAction($user, 'UNLINK', [
            'accountId' => $account->getId(),
            'riotId' => $account->getRiotId(),
            'puuid' => $account->getPuuid(),
        ]);

        $this->em->flush();
        $this->registrationSyncService->syncUserOpenRegistrations($user);
    }

    public function setPrimaryAccount(User $user, int $accountId): void
    {
        $targetAccount = $this->accountRepository->find($accountId);

        if (!$targetAccount || $targetAccount->getUser()?->getId() !== $user->getId()) {
            throw new BadRequestHttpException('Аккаунт не найден');
        }

        if ($targetAccount->isUnlinked()) {
            throw new BadRequestHttpException('Нельзя сделать основным отвязанный аккаунт');
        }

        foreach ($user->getRiotLeagueAccounts() as $acc) {
            $acc->setIsPrimary($acc->getId() === $targetAccount->getId());
        }

        $this->logAction($user, 'SET_PRIMARY', [
            'accountId' => $targetAccount->getId(),
            'riotId' => $targetAccount->getRiotId(),
        ]);

        $this->em->flush();
        $this->registrationSyncService->syncUserOpenRegistrations($user);
    }

    public function recordRankSync(User $user, UserRiotLeagueAccount $account): void
    {
        $this->logAction($user, 'RANK_UPDATE', [
            'accountId' => $account->getId(),
            'riotId' => $account->getRiotId(),
            'rank' => $account->getLolRank(),
        ]);
        $this->em->flush();
    }

    private function logAction(User $user, string $action, array $details): void
    {
        $log = new AccountAuditLog();
        $log->setUser($user);
        $log->setAction($action);
        $log->setDetails($details);
        $this->em->persist($log);
    }
}
