<?php

namespace App\Service;

use App\Entity\TournamentRegistration;
use App\EventSubscriber\DeferredRiotStatsSyncSubscriber;
use App\Entity\User;
use App\Exception\ApiException;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class TournamentRegistrationService
{
    public function __construct(
        private readonly TournamentRepository $tournamentRepository,
        private readonly TournamentRegistrationRepository $registrationRepository,
        private readonly UserAccountService $accountService,
        private readonly RiotApiService $riotApiService,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly ?\App\Service\Riot\RiotAccountStatsSyncService $statsSyncService = null,
        private readonly ?DeferredRiotStatsSyncSubscriber $deferredStatsSync = null,
    ) {}

    /**
     * @return TournamentRegistration[]
     */
    public function registerUser(User $user, int $tournamentId, array $payload): array
    {
        $tournament = $this->tournamentRepository->find($tournamentId);
        if (!$tournament) {
            throw new ApiException(
                'TOURNAMENT_NOT_FOUND',
                'Tournament not found',
                Response::HTTP_NOT_FOUND,
            );
        }

        if (!in_array($tournament->getStatus(), ['registration', 'checkin'], true)) {
            throw new ApiException(
                'REGISTRATION_CLOSED',
                'Registration for this tournament is closed',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $alreadyRegistered = $this->registrationRepository->findOneBy([
            'tournament' => $tournament,
            'user' => $user,
        ]);

        if ($alreadyRegistered) {
            throw new ApiException(
                'ALREADY_REGISTERED',
                'You are already registered for this tournament',
                Response::HTTP_BAD_REQUEST,
            );
        }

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
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to link Riot account during tournament registration', [
                        'userId' => $user->getId(),
                        'tournamentId' => $tournamentId,
                        'riotId' => $riotId,
                        'region' => $region,
                        'reason' => $e->getMessage(),
                    ]);

                    throw new ApiException(
                        'ACCOUNT_LINK_FAILED',
                        sprintf('Account #%d: %s', $index + 1, $e->getMessage()),
                        Response::HTTP_BAD_REQUEST,
                        [
                            'index' => $index + 1,
                            'reason' => $e->getMessage(),
                        ],
                        $e,
                    );
                }
            }
        }

        if ($chosenPrimaryId !== null) {
            $currentPrimary = $user->getPrimaryRiotLeagueAccount();
            if (!$currentPrimary || $currentPrimary->getId() !== $chosenPrimaryId) {
                $this->accountService->setPrimaryAccount($user, $chosenPrimaryId);
            }
        }

        $primaryAccount = $user->getPrimaryRiotLeagueAccount();
        if (!$primaryAccount) {
            throw new ApiException(
                'PRIMARY_ACCOUNT_REQUIRED',
                'Specify a primary Riot ID in your profile or in the registration form',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $links = $this->riotApiService->buildExternalLinks(
            $primaryAccount->getRiotId(),
            $primaryAccount->getRegion() ?? 'euw1',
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
        if ($tournament->getStatus() === 'checkin') {
            $registration->setCheckinStatus('confirmed');
            $registration->setCheckedInAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        }

        $this->em->persist($registration);
        $this->em->flush();

        if ($primaryAccount->getId() !== null && ($this->statsSyncService === null || !$this->statsSyncService->hasPopulatedStats($primaryAccount->getStatsJson()))) {
            if ($this->deferredStatsSync !== null) {
                $this->deferredStatsSync->enqueue($primaryAccount->getId(), $tournamentId);
            } else {
                try {
                    $this->statsSyncService?->syncAccountById($primaryAccount->getId());
                } catch (\Throwable) {
                }
            }
        }

        return [$registration];
    }
}
