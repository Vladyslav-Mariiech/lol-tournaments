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
        private readonly EntityManagerInterface $em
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

        $accountsData = $payload['accounts'] ?? [];
        if (empty($accountsData) || !is_array($accountsData)) {
            throw new BadRequestHttpException('Укажите хотя бы один аккаунт для регистрации');
        }

        $createdRegistrations = [];

        foreach ($accountsData as $index => $item) {
            $itemNum = $index + 1;
            $accountId = $item['accountId'] ?? null;
            $riotId = trim($item['riotId'] ?? '');
            $region = trim($item['region'] ?? 'euw1');

            if ($accountId) {
                $targetAccount = null;
                foreach ($user->getLolAccounts() as $acc) {
                    if ($acc->getId() === (int)$accountId && !$acc->isUnlinked()) {
                        $targetAccount = $acc;
                        break;
                    }
                }

                if (!$targetAccount) {
                    throw new BadRequestHttpException(sprintf('Запись #%d: Выбранный аккаунт не найден или отвязан', $itemNum));
                }
            } else {
                if (empty($riotId)) {
                    throw new BadRequestHttpException(sprintf('Запись #%d: Укажите Riot ID или выберите привязанный аккаунт', $itemNum));
                }

                try {
                    $targetAccount = $this->accountService->linkAccount($user, $riotId, $region);
                } catch (\Exception $e) {
                    throw new BadRequestHttpException(sprintf('Запись #%d: %s', $itemNum, $e->getMessage()));
                }
            }

            // Проверяем дубликат Riot ID на текущем турнире
            $existingRegistration = $this->registrationRepository->createQueryBuilder('r')
                ->where('r.tournament = :tournament')
                ->andWhere('r.opggUrl LIKE :opgg')
                ->setParameter('tournament', $tournament)
                ->setParameter('opgg', '%' . urlencode($targetAccount->getGameName()) . '%')
                ->getQuery()
                ->getOneOrNullResult();

            if ($existingRegistration) {
                throw new BadRequestHttpException(sprintf('Запись #%d: Аккаунт %s уже зарегистрирован на этот турнир', $itemNum, $targetAccount->getRiotId()));
            }

            $links = $this->riotApiService->buildExternalLinks($targetAccount->getRiotId(), $targetAccount->getRegion());

            $registration = new TournamentRegistration();
            $registration->setTournament($tournament);
            $registration->setUser($user);
            $registration->setLolRank($targetAccount->getLolRank());
            $registration->setOpggUrl($links['opgg']);
            $registration->setLeagueofgraphsUrl($links['leagueOfGraphs']);
            $registration->setDpmUrl($links['dpm']);
            $registration->setIsCaptainWilling((bool)($item['isCaptainWilling'] ?? false));

            $this->em->persist($registration);
            $createdRegistrations[] = $registration;
        }

        $this->em->flush();

        return $createdRegistrations;
    }
}
