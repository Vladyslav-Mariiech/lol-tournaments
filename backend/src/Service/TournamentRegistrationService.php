<?php

namespace App\Service;

use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\EventSubscriber\DeferredRiotStatsSyncSubscriber;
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
        $selectedSecondaryAccounts = [];

        foreach ($accountsData as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            if (!empty($item['isCaptainWilling'])) {
                $captainWilling = true;
            }

            $accountId = $item['accountId'] ?? null;
            $rawRiotId = trim((string) ($item['riotId'] ?? ''));
            $region = trim((string) ($item['region'] ?? 'euw1'));

            // Индекс 0 — основной аккаунт (привязывается к профилю в мягком режиме)
            if ($index === 0) {
                if ($accountId) {
                    $chosenPrimaryId = (int) $accountId;
                } elseif ($rawRiotId !== '') {
                    try {
                        $linked = $this->accountService->linkAccount($user, $rawRiotId, $region, true);
                        $chosenPrimaryId = $linked->getId();
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to link primary Riot account during tournament registration', [
                            'userId' => $user->getId(),
                            'tournamentId' => $tournamentId,
                            'riotId' => $rawRiotId,
                            'region' => $region,
                            'reason' => $e->getMessage(),
                        ]);

                        throw new ApiException(
                            'ACCOUNT_LINK_FAILED',
                            $e->getMessage(),
                            Response::HTTP_BAD_REQUEST,
                            [
                                'index' => 1,
                                'reason' => $e->getMessage(),
                            ],
                            $e,
                        );
                    }
                }
                continue;
            }

            // Индекс >= 1 — твинк-аккаунты (лёгкий режим: не пишем в БД профилей и не блокируем из-за чужих привязок)
            if ($accountId) {
                foreach ($user->getRiotLeagueAccounts() as $acc) {
                    if (!$acc->isUnlinked() && $acc->getId() === (int) $accountId) {
                        $selectedSecondaryAccounts[] = [
                            'riotId' => $acc->getRiotId(),
                            'region' => $acc->getRegion() ?? 'euw1',
                            'lolRank' => $acc->getLolRank() ?? 'Unranked',
                        ];
                        break;
                    }
                }
            } elseif ($rawRiotId !== '') {
                if (!str_contains($rawRiotId, '#')) {
                    throw new ApiException(
                        'INVALID_RIOT_ID_FORMAT',
                        'Invalid Riot ID format. Expected GameName#TAG',
                        Response::HTTP_BAD_REQUEST,
                    );
                }

                $resolvedRiotId = $rawRiotId;
                $resolvedRegion = $region !== '' ? $region : 'euw1';
                $resolvedRank = 'Unranked';

                try {
                    $riotData = $this->riotApiService->getPlayerData($rawRiotId, $resolvedRegion);
                    if ($riotData !== null) {
                        $resolvedRiotId = ($riotData['gameName'] ?? '') . '#' . ($riotData['tagLine'] ?? '');
                        $resolvedRegion = $riotData['foundRegion'] ?? $resolvedRegion;
                        $resolvedRank = $riotData['rankDisplay'] ?? 'Unranked';
                    }
                } catch (\Throwable $e) {
                    $this->logger->info('Soft Riot lookup skipped for alt account during registration', [
                        'userId' => $user->getId(),
                        'riotId' => $rawRiotId,
                        'reason' => $e->getMessage(),
                    ]);
                }

                $selectedSecondaryAccounts[] = [
                    'riotId' => $resolvedRiotId,
                    'region' => $resolvedRegion,
                    'lolRank' => $resolvedRank,
                ];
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

        // Проверка уникальности основного аккаунта внутри конкретного турнира
        $primaryNormalized = mb_strtolower(trim($primaryAccount->getRiotId()));
        foreach ($this->registrationRepository->findBy(['tournament' => $tournament]) as $existingReg) {
            $existingNormalized = mb_strtolower(trim((string) $existingReg->getRiotId()));
            if ($existingNormalized !== '' && $existingNormalized === $primaryNormalized) {
                throw new ApiException(
                    'RIOT_ID_ALREADY_IN_TOURNAMENT',
                    sprintf('Riot ID %s is already registered in this tournament', $primaryAccount->getRiotId()),
                    Response::HTTP_BAD_REQUEST,
                    ['riotId' => $primaryAccount->getRiotId()],
                );
            }
        }

        // Дедупликация твинков и исключение совпадения с мейном
        $dedupedAlts = [];
        $seenAltKeys = [$primaryNormalized => true];
        foreach ($selectedSecondaryAccounts as $alt) {
            $key = mb_strtolower(trim((string) ($alt['riotId'] ?? '')));
            if ($key === '' || isset($seenAltKeys[$key])) {
                continue;
            }
            $seenAltKeys[$key] = true;
            $dedupedAlts[] = $alt;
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
        $registration->setSecondaryAccounts($dedupedAlts);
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
