<?php

namespace App\Service;

use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TournamentRegistrationService
{
    public function __construct(
        private readonly TournamentRepository $tournamentRepository,
        private readonly TournamentRegistrationRepository $registrationRepository,
        private readonly UserAccountService $accountService,
        private readonly RiotApiService $riotApiService,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @return TournamentRegistration[]
     */
    public function registerUser(User $user, int $tournamentId, array $payload): array
    {
        $tournament = $this->tournamentRepository->find($tournamentId);
        if (!$tournament) {
            throw new NotFoundHttpException('Турнир не найден');
        }

        if ($tournament->getStatus() !== 'registration') {
            throw new BadRequestHttpException('Регистрация на этот турнир закрыта');
        }

        $alreadyRegistered = $this->registrationRepository->findOneBy([
            'tournament' => $tournament,
            'user' => $user,
        ]);

        if ($alreadyRegistered) {
            throw new BadRequestHttpException('Вы уже зарегистрированы на этот турнир');
        }

        // 1. Привязываем новые аккаунты, если они переданы в форме регистрации
        $accountsData = is_array($payload['accounts'] ?? null) ? $payload['accounts'] : [];
        $captainWilling = (bool) ($payload['isCaptainWilling'] ?? false);
        $chosenPrimaryId = isset($payload['primaryAccountId']) ? (int) $payload['primaryAccountId'] : null;

        foreach ($accountsData as $index => $item) {
            if (!empty($item['isCaptainWilling'])) {
                $captainWilling = true;
            }

            $accountId = $item['accountId'] ?? null;
            if ($accountId && $chosenPrimaryId === null && $index === 0) {
                $chosenPrimaryId = (int) $accountId;
            }

            if (!$accountId && !empty(trim((string) ($item['riotId'] ?? '')))) {
                $riotId = trim((string) $item['riotId']);
                $region = trim((string) ($item['region'] ?? 'euw1'));
                $makePrimary = (bool) ($item['isPrimary'] ?? ($index === 0 && $chosenPrimaryId === null));

                try {
                    $linked = $this->accountService->linkAccount($user, $riotId, $region, $makePrimary);
                    if ($makePrimary) {
                        $chosenPrimaryId = $linked->getId();
                    }
                } catch (\Exception $e) {
                    throw new BadRequestHttpException(sprintf('Аккаунт #%d: %s', $index + 1, $e->getMessage()));
                }
            }
        }

        // 2. Если игрок выбрал конкретный аккаунт как основной при подаче заявки — фиксируем это в профиле
        if ($chosenPrimaryId !== null) {
            $currentPrimary = $user->getPrimaryRiotLeagueAccount();
            if (!$currentPrimary || $currentPrimary->getId() !== $chosenPrimaryId) {
                $this->accountService->setPrimaryAccount($user, $chosenPrimaryId);
            }
        }

        // 3. Создаём единую заявку по основному аккаунту + прикрепляем список твинков
        $primaryAccount = $user->getPrimaryRiotLeagueAccount();
        if (!$primaryAccount) {
            throw new BadRequestHttpException('Укажите основной Riot ID в профиле или в форме регистрации');
        }

        $links = $this->riotApiService->buildExternalLinks(
            $primaryAccount->getRiotId(),
            $primaryAccount->getRegion() ?? 'euw1'
        );

        $registration = new TournamentRegistration();
        $registration->setTournament($tournament);
        $registration->setUser($user);
        $registration->setRiotId($primaryAccount->getRiotId());
        $registration->setRegion($primaryAccount->getRegion());
        $registration->setLolRank($primaryAccount->getLolRank());
        $registration->setSecondaryAccounts($user->getSecondaryRiotLeagueAccountsData());
        $registration->setOpggUrl($links['opgg']);
        $registration->setLeagueofgraphsUrl($links['leagueOfGraphs']);
        $registration->setDpmUrl($links['dpm']);
        $registration->setIsCaptainWilling($captainWilling);

        $this->em->persist($registration);
        $this->em->flush();

        return [$registration];
    }
}
