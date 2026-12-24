<?php

namespace App\Controller;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Exception\ApiException;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Security\Voter\TournamentVoter;
use App\Service\League\RankTierResolver;
use App\Service\TournamentEventPublisher;
use App\Service\TournamentRegistrationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/tournaments')]
class TournamentController extends AbstractController
{
    #[Route('', name: 'api_tournaments_list', methods: ['GET'])]
    public function list(
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournaments = $tournamentRepository->findBy([], ['createdAt' => 'DESC']);

        $data = array_map(function (Tournament $t) use ($registrationRepository, $user): array {
            $registeredCount = $registrationRepository->count(['tournament' => $t]);
            $myRegsCount = $user ? $registrationRepository->count(['tournament' => $t, 'user' => $user]) : 0;

            return [
                'id' => $t->getId(),
                'name' => $t->getName(),
                'format' => $t->getFormat(),
                'status' => $t->getStatus(),
                'maxTeams' => $t->getMaxTeams(),
                'registeredTeams' => $registeredCount,
                'isRegistered' => $myRegsCount > 0,
                'myRegistrationsCount' => $myRegsCount,
                'ratingAdjustmentDate' => $t->getRatingAdjustmentDate()?->format('Y-m-d H:i'),
                'draftDate' => $t->getDraftDate()?->format('Y-m-d H:i'),
                'startDate' => $t->getStartDate()?->format('Y-m-d H:i'),
                'bannerUrl' => $t->getBannerUrl(),
                'canManage' => $user !== null && $this->isGranted(TournamentVoter::MANAGE, $t),
            ];
        }, $tournaments);

        return $this->json($data);
    }

    #[Route('/{id}', name: 'api_tournaments_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        RankTierResolver $rankResolver,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json([
                'code' => 'TOURNAMENT_NOT_FOUND',
                'error' => 'Tournament not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $totalRegistered = $registrationRepository->count(['tournament' => $tournament]);
        $myRegistrations = [];
        $myTeam = null;

        if ($user) {
            $userRegs = $registrationRepository->findBy(
                ['tournament' => $tournament, 'user' => $user],
                ['id' => 'ASC']
            );

            $primaryAcc = $user->getPrimaryRiotLeagueAccount();
            $myRegIds = [];

            foreach ($userRegs as $reg) {
                $myRegIds[] = $reg->getId();
                $lolRank = $reg->getLolRank() ?? 'Unranked';

                $myRegistrations[] = [
                    'id' => $reg->getId(),
                    'riotId' => $reg->getRiotId() ?? $primaryAcc?->getRiotId() ?? $user->getUsername(),
                    'region' => $reg->getRegion() ?? $primaryAcc?->getRegion() ?? 'EUW',
                    'lolRank' => $lolRank,
                    'tierSlug' => $rankResolver->getTierSlug($lolRank),
                    'secondaryAccounts' => $reg->getSecondaryAccounts(),
                    'isCaptainWilling' => $reg->isCaptainWilling(),
                    'checkinStatus' => $reg->getCheckinStatus(),
                    'checkedInAt' => $reg->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
                    'cost' => $rankResolver->getRegistrationCost($tournament, $reg),
                'customCost' => $reg->getCustomCost(),
                    'links' => [
                        'opgg' => $reg->getOpggUrl(),
                        'leagueOfGraphs' => $reg->getLeagueofgraphsUrl(),
                        'dpm' => $reg->getDpmUrl(),
                    ],
                    'stats' => self::resolveRegistrationStats($reg, $user, $primaryAcc),
                    'registeredAt' => $reg->getRegisteredAt()?->format(\DateTimeInterface::ATOM),
                ];
            }

            if ($myRegIds !== []) {
                $teams = $em->getRepository(DraftTeam::class)->findBy(['tournament' => $tournament]);
                foreach ($teams as $team) {
                    if (in_array($team->getCaptain()?->getId(), $myRegIds, true)) {
                        $myTeam = [
                            'teamId' => $team->getId(),
                            'teamName' => $team->getName(),
                            'seedOrder' => $team->getSeedOrder(),
                            'role' => 'captain',
                        ];
                        break;
                    }
                }

                if ($myTeam === null) {
                    $picks = $em->getRepository(DraftPick::class)->findBy(['tournament' => $tournament]);
                    foreach ($picks as $pick) {
                        if ($pick->getRegistration() && in_array($pick->getRegistration()->getId(), $myRegIds, true)) {
                            $myTeam = [
                                'teamId' => $pick->getTeam()->getId(),
                                'teamName' => $pick->getTeam()->getName(),
                                'seedOrder' => $pick->getTeam()->getSeedOrder(),
                                'role' => 'player',
                                'roundNumber' => $pick->getRoundNumber(),
                            ];
                            break;
                        }
                    }
                }
            }
        }

        $confirmedCount = $registrationRepository->count(['tournament' => $tournament, 'checkinStatus' => 'confirmed']);
        $standbyCount = $registrationRepository->count(['tournament' => $tournament, 'checkinStatus' => 'standby']);
        $pendingCount = max(0, $totalRegistered - $confirmedCount - $standbyCount);

        return $this->json([
            'id' => $tournament->getId(),
            'name' => $tournament->getName(),
            'format' => $tournament->getFormat(),
            'status' => $tournament->getStatus(),
            'draftLobbyPhase' => $tournament->getDraftLobbyPhase(),
            'maxTeams' => $tournament->getMaxTeams(),
            'registeredTeams' => $totalRegistered,
            'checkinStats' => [
                'total' => $totalRegistered,
                'confirmed' => $confirmedCount,
                'pending' => $pendingCount,
                'standby' => $standbyCount,
            ],
            'checkinOpensAt' => $tournament->getCheckinOpensAt()?->format(\DateTimeInterface::ATOM),
            'checkinDeadline' => $tournament->getCheckinDeadline()?->format(\DateTimeInterface::ATOM),
            'ratingAdjustmentDate' => $tournament->getRatingAdjustmentDate()?->format('Y-m-d H:i'),
            'draftDate' => $tournament->getDraftDate()?->format('Y-m-d H:i'),
            'startDate' => $tournament->getStartDate()?->format('Y-m-d H:i'),
            'bannerUrl' => $tournament->getBannerUrl(),
            'draftMode' => $tournament->getDraftMode(),
            'teamBudget' => $tournament->getTeamBudget(),
            'rankCosts' => $tournament->getRankCosts(),
            'rules' => $tournament->getRules(),
            'isRegistered' => count($myRegistrations) > 0,
            'myRegistrations' => $myRegistrations,
            'myTeam' => $myTeam,
            'canManage' => $user !== null && $this->isGranted(TournamentVoter::MANAGE, $tournament),
            'canDelete' => $user !== null && $this->isGranted(TournamentVoter::DELETE, $tournament),
            'createdBy' => $tournament->getCreatedBy() ? $this->serializeBriefUser($tournament->getCreatedBy()) : null,
            'coOrganizers' => array_values(array_map(
                fn (User $co): array => $this->serializeBriefUser($co),
                $tournament->getCoOrganizers()->toArray()
            )),
        ]);
    }

    #[Route('/upload-banner', name: 'api_tournaments_upload_banner', methods: ['POST'])]
    #[IsGranted('ROLE_ORGANIZER')]
    public function uploadBanner(Request $request, LoggerInterface $logger): JsonResponse
    {
        try {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                $logger->warning('Tournament banner upload rejected: missing file or post_max_size exceeded');

                return $this->json([
                    'code' => 'BANNER_FILE_MISSING',
                    'error' => 'Image file was not received (post_max_size may be exceeded)',
                ], Response::HTTP_BAD_REQUEST);
            }

            if (!$file->isValid()) {
                $logger->warning('Tournament banner upload rejected: invalid uploaded file', [
                    'uploadErrorCode' => $file->getError(),
                    'reason' => $file->getErrorMessage(),
                ]);

                return $this->json([
                    'code' => 'BANNER_UPLOAD_INVALID',
                    'error' => 'Uploaded file is invalid: ' . $file->getErrorMessage(),
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($file->getSize() > 8 * 1024 * 1024) {
                return $this->json([
                    'code' => 'BANNER_TOO_LARGE',
                    'error' => 'Maximum image size is 8 MB',
                ], Response::HTTP_BAD_REQUEST);
            }

            $imageInfo = @getimagesize($file->getPathname());
            $typeMap = [
                \IMAGETYPE_JPEG => 'jpg',
                \IMAGETYPE_PNG => 'png',
                \IMAGETYPE_WEBP => 'webp',
            ];

            if ($imageInfo === false || !isset($typeMap[$imageInfo[2]])) {
                return $this->json([
                    'code' => 'BANNER_UNSUPPORTED_FORMAT',
                    'error' => 'Only PNG, JPG, and WebP formats are supported',
                ], Response::HTTP_BAD_REQUEST);
            }

            $projectDir = (string) $this->getParameter('kernel.project_dir');
            $uploadDir = $projectDir . '/public/uploads/tournaments';
            if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                $logger->error('Failed to create tournament banner upload directory', [
                    'uploadDir' => $uploadDir,
                ]);

                return $this->json([
                    'code' => 'BANNER_STORAGE_ERROR',
                    'error' => 'Failed to initialize upload directory',
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $baseName = bin2hex(random_bytes(12));

            if (function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
                $raw = file_get_contents($file->getPathname());
                $src = $raw !== false ? @imagecreatefromstring($raw) : false;
                if ($src !== false) {
                    $width = imagesx($src);
                    $height = imagesy($src);
                    if ($width > 1400) {
                        $newWidth = 1400;
                        $newHeight = (int) round($height * ($newWidth / $width));
                        $resized = imagecreatetruecolor($newWidth, $newHeight);
                        imagealphablending($resized, false);
                        imagesavealpha($resized, true);
                        imagecopyresampled($resized, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                        imagedestroy($src);
                        $src = $resized;
                    } else {
                        imagepalettetotruecolor($src);
                        imagealphablending($src, true);
                        imagesavealpha($src, true);
                    }

                    $filename = $baseName . '.webp';
                    if (@imagewebp($src, $uploadDir . '/' . $filename, 84)) {
                        imagedestroy($src);

                        return $this->json(['url' => '/uploads/tournaments/' . $filename], Response::HTTP_CREATED);
                    }
                    imagedestroy($src);
                }
            }

            $filename = $baseName . '.' . $typeMap[$imageInfo[2]];
            $file->move($uploadDir, $filename);

            return $this->json(['url' => '/uploads/tournaments/' . $filename], Response::HTTP_CREATED);
        } catch (\Throwable $e) {
            $logger->error('Unexpected error while uploading tournament banner', [
                'exception' => $e,
            ]);

            return $this->json([
                'code' => 'BANNER_UPLOAD_FAILED',
                'error' => 'Failed to process uploaded banner',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('', name: 'api_tournaments_create', methods: ['POST'])]
    #[IsGranted('ROLE_ORGANIZER')]
    public function create(
        Request $request,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        LoggerInterface $logger,
        #[CurrentUser] ?User $user,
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
            $tournament->setCreatedBy($user);
            $tournament->setName($name);
            $tournament->setFormat((string) ($payload['format'] ?? '5v5'));
            $tournament->setMaxTeams((int) ($payload['maxTeams'] ?? 16));

            if (($ratingAdjustmentDate = $this->parseDateTime($payload['ratingAdjustmentDate'] ?? null, 'ratingAdjustmentDate')) !== null) {
                $tournament->setRatingAdjustmentDate($ratingAdjustmentDate);
            }

            if (($draftDate = $this->parseDateTime($payload['draftDate'] ?? null, 'draftDate')) !== null) {
                $tournament->setDraftDate($draftDate);
            }

            if (($startDate = $this->parseDateTime($payload['startDate'] ?? null, 'startDate')) !== null) {
                $tournament->setStartDate($startDate);
            }

            $bannerUrl = isset($payload['bannerUrl']) ? trim((string) $payload['bannerUrl']) : '';
            if ($bannerUrl !== '') {
                $tournament->setBannerUrl(mb_substr($bannerUrl, 0, 512));
            }

            $em->persist($tournament);
            $em->flush();

            $eventPublisher->publishTournamentChanged((int) $tournament->getId(), 'tournament_created');

            return $this->json([
                'message' => 'Tournament created successfully',
                'id' => $tournament->getId(),
            ], Response::HTTP_CREATED);
        } catch (BadRequestHttpException $e) {
            return $this->json([
                'code' => 'INVALID_DATE_FORMAT',
                'error' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $logger->error('Failed to create tournament', [
                'name' => $name,
                'exception' => $e,
            ]);

            return $this->json([
                'code' => 'TOURNAMENT_CREATE_FAILED',
                'error' => 'Failed to create tournament',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/{id}/register', name: 'api_tournaments_register', methods: ['POST'])]
    public function register(
        int $id,
        Request $request,
        TournamentRegistrationService $registrationService,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json([
                'code' => 'AUTH_REQUIRED',
                'error' => 'Authentication required',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode($request->getContent(), true) ?? [];

        try {
            $registrations = $registrationService->registerUser($user, $id, $payload);
            $eventPublisher->publishTournamentChanged($id, 'registration_created');

            return $this->json([
                'message' => 'Successfully registered for the tournament',
                'totalRegistered' => count($registrations),
            ], Response::HTTP_CREATED);
        } catch (ApiException $e) {
            return $this->json([
                'code' => $e->getErrorCode(),
                'error' => $e->getMessage(),
                'params' => $e->getParams(),
            ], $e->getStatusCode());
        } catch (NotFoundHttpException $e) {
            return $this->json([
                'code' => 'TOURNAMENT_NOT_FOUND',
                'error' => $e->getMessage(),
            ], Response::HTTP_NOT_FOUND);
        } catch (BadRequestHttpException $e) {
            return $this->json([
                'code' => 'REGISTRATION_FAILED',
                'error' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/{id}/my-registrations/{regId}/captain', name: 'api_tournaments_toggle_my_captain', methods: ['PATCH'])]
    public function toggleMyCaptain(
        int $id,
        int $regId,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json([
                'code' => 'AUTH_REQUIRED',
                'error' => 'Authentication required',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $reg = $em->getRepository(TournamentRegistration::class)->find($regId);
        if (!$reg || $reg->getTournament()?->getId() !== $id || $reg->getUser()?->getId() !== $user->getId()) {
            return $this->json([
                'code' => 'REGISTRATION_NOT_FOUND',
                'error' => 'Registration not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($reg->getTournament()->getStatus() !== 'registration') {
            return $this->json([
                'code' => 'REGISTRATION_CLOSED',
                'error' => 'Registration is already closed',
            ], Response::HTTP_BAD_REQUEST);
        }

        $reg->setIsCaptainWilling(!$reg->isCaptainWilling());
        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'registration_updated');

        return $this->json([
            'id' => $reg->getId(),
            'isCaptainWilling' => $reg->isCaptainWilling(),
        ]);
    }

    #[Route('/{id}/my-registrations/{regId}', name: 'api_tournaments_withdraw_my_reg', methods: ['DELETE'])]
    public function withdrawMyRegistration(
        int $id,
        int $regId,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json([
                'code' => 'AUTH_REQUIRED',
                'error' => 'Authentication required',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $reg = $em->getRepository(TournamentRegistration::class)->find($regId);
        if (!$reg || $reg->getTournament()?->getId() !== $id || $reg->getUser()?->getId() !== $user->getId()) {
            return $this->json([
                'code' => 'REGISTRATION_NOT_FOUND',
                'error' => 'Registration not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($reg->getTournament()->getStatus() !== 'registration') {
            return $this->json([
                'code' => 'WITHDRAW_AFTER_DRAFT_FORBIDDEN',
                'error' => 'Cannot withdraw registration after draft has started',
            ], Response::HTTP_BAD_REQUEST);
        }

        $em->remove($reg);
        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'registration_deleted');

        return $this->json(['deleted' => true]);
    }

    #[Route('/{id}/checkin/open', name: 'api_tournaments_checkin_open', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function openCheckin(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (in_array($tournament->getStatus(), ['draft', 'active', 'completed'], true)) {
            return $this->json(['error' => 'Cannot open check-in after draft has started'], Response::HTTP_BAD_REQUEST);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $durationMinutes = max(0, min(1440, (int) ($payload['durationMinutes'] ?? 30)));
        $now = new \DateTime('now', new \DateTimeZone('UTC'));

        $tournament->setStatus('checkin');
        $tournament->setCheckinOpensAt($now);
        $tournament->setCheckinDeadline(
            $durationMinutes > 0 ? (clone $now)->modify(sprintf('+%d minutes', $durationMinutes)) : null
        );

        $regs = $registrationRepository->findBy(['tournament' => $tournament]);
        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() === 'standby') {
                $reg->setCheckinStatus('pending');
            }
        }

        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'checkin_opened');

        return $this->json([
            'status' => $tournament->getStatus(),
            'checkinOpensAt' => $tournament->getCheckinOpensAt()?->format(\DateTimeInterface::ATOM),
            'checkinDeadline' => $tournament->getCheckinDeadline()?->format(\DateTimeInterface::ATOM),
        ]);
    }

    #[Route('/{id}/checkin/confirm', name: 'api_tournaments_checkin_confirm', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function confirmMyCheckin(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!in_array($tournament->getStatus(), ['registration', 'checkin'], true)) {
            return $this->json(['error' => 'Check-in window is already closed'], Response::HTTP_BAD_REQUEST);
        }

        $regs = $registrationRepository->findBy(['tournament' => $tournament, 'user' => $user]);
        if ($regs === []) {
            return $this->json(['error' => 'You are not registered for this tournament'], Response::HTTP_BAD_REQUEST);
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $confirmedIds = [];

        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() === 'standby') {
                return $this->json([
                    'code' => 'CHECKIN_MISSED_STANDBY',
                    'error' => 'Check-in deadline passed; you were moved to standby. Contact an organizer.',
                ], Response::HTTP_BAD_REQUEST);
            }
            $reg->setCheckinStatus('confirmed');
            if ($reg->getCheckedInAt() === null) {
                $reg->setCheckedInAt($now);
            }
            $confirmedIds[] = $reg->getId();
        }

        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'checkin_confirmed');

        return $this->json([
            'confirmedIds' => $confirmedIds,
            'checkinStatus' => 'confirmed',
            'checkedInAt' => $now->format(\DateTimeInterface::ATOM),
        ]);
    }

    #[Route('/{id}/checkin/close', name: 'api_tournaments_checkin_close', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function closeCheckin(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $regs = $registrationRepository->findBy(['tournament' => $tournament]);
        $movedToStandby = 0;
        $confirmedCount = 0;

        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() === 'confirmed') {
                $confirmedCount++;
            } elseif ($reg->getCheckinStatus() === 'pending') {
                $reg->setCheckinStatus('standby');
                $reg->setCheckedInAt(null);
                $movedToStandby++;
            }
        }

        $tournament->setStatus('closed');
        $tournament->setDraftLobbyPhase('assigning_captains');
        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'checkin_closed');

        return $this->json([
            'status' => $tournament->getStatus(),
            'confirmedCount' => $confirmedCount,
            'movedToStandby' => $movedToStandby,
        ]);
    }

    #[Route('/{id}/checkin/confirm', name: 'api_tournaments_checkin_cancel', methods: ['DELETE'], requirements: ['id' => '\d+' ])]
    public function cancelMyCheckin(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!in_array($tournament->getStatus(), ['registration', 'checkin'], true)) {
            return $this->json(['error' => 'Check-in window is already closed'], Response::HTTP_BAD_REQUEST);
        }

        $regs = $registrationRepository->findBy(['tournament' => $tournament, 'user' => $user]);
        if ($regs === []) {
            return $this->json(['error' => 'You are not registered for this tournament'], Response::HTTP_BAD_REQUEST);
        }

        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() === 'confirmed') {
                $reg->setCheckinStatus('pending');
                $reg->setCheckedInAt(null);
            }
        }

        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'checkin_cancelled');

        return $this->json([
            'checkinStatus' => 'pending',
        ]);
    }

    #[Route('/{id}/checkin/reset', name: 'api_tournaments_checkin_reset', methods: ['POST'], requirements: ['id' => '\d+' ])]
    public function resetCheckin(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (in_array($tournament->getStatus(), ['draft', 'active', 'completed'], true)) {
            return $this->json(['error' => 'Cannot reset check-in after draft has started'], Response::HTTP_BAD_REQUEST);
        }

        $tournament->setStatus('registration');
        $tournament->setCheckinOpensAt(null);
        $tournament->setCheckinDeadline(null);

        $regs = $registrationRepository->findBy(['tournament' => $tournament]);
        foreach ($regs as $reg) {
            $reg->setCheckinStatus('pending');
            $reg->setCheckedInAt(null);
        }

        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'checkin_reset');

        return $this->json([
            'status' => $tournament->getStatus(),
        ]);
    }

    #[Route('/{id}/checkin/confirm-all', name: 'api_tournaments_checkin_confirm_all', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function confirmAllCheckin(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (in_array($tournament->getStatus(), ['draft', 'active', 'completed'], true)) {
            return $this->json(['error' => 'Cannot modify check-in after draft has started'], Response::HTTP_BAD_REQUEST);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $includeStandby = (bool) ($payload['includeStandby'] ?? false);

        $regs = $registrationRepository->findBy(['tournament' => $tournament]);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $confirmedNow = 0;
        $totalConfirmed = 0;

        foreach ($regs as $reg) {
            $status = $reg->getCheckinStatus();
            if ($status === 'confirmed') {
                $totalConfirmed++;
                continue;
            }
            if ($status === 'pending' || ($includeStandby && $status === 'standby')) {
                $reg->setCheckinStatus('confirmed');
                if ($reg->getCheckedInAt() === null) {
                    $reg->setCheckedInAt($now);
                }
                $confirmedNow++;
                $totalConfirmed++;
            }
        }

        $em->flush();
        if ($confirmedNow > 0) {
            $eventPublisher->publishTournamentChanged($id, 'checkin_bulk_confirmed');
        }

        return $this->json([
            'status' => $tournament->getStatus(),
            'confirmedNow' => $confirmedNow,
            'confirmedCount' => $totalConfirmed,
        ]);
    }

    #[Route('/{id}/registrations', name: 'app_admin_tournament_registrations', methods: ['GET'])]
    public function getRegistrations(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        RankTierResolver $rankResolver,
        EntityManagerInterface $em,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);

        if (!$tournament) {
            return $this->json([
                'code' => 'TOURNAMENT_NOT_FOUND',
                'error' => 'Tournament not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $registrations = $registrationRepository->findBy(
            ['tournament' => $tournament],
            ['registeredAt' => 'ASC']
        );

        $regIdByUserId = [];
        foreach ($registrations as $r) {
            $uid = $r->getUser()?->getId();
            if ($uid !== null) {
                $regIdByUserId[$uid] = $r->getId();
            }
        }

        $canManage = $this->isGranted(TournamentVoter::MANAGE, $tournament);

        $activeAccountsByRiotId = [];
        if ($canManage) {
            $allActiveAccounts = $em->getRepository(\App\Entity\UserRiotLeagueAccount::class)->findBy([
                'isUnlinked' => false,
            ]);
            foreach ($allActiveAccounts as $acc) {
                $key = mb_strtolower(trim($acc->getRiotId()));
                if ($key !== '') {
                    $activeAccountsByRiotId[$key][] = $acc;
                }
            }
        }

        $data = array_map(static function (TournamentRegistration $reg) use ($rankResolver, $tournament, $activeAccountsByRiotId, $regIdByUserId, $canManage): array {
            $user = $reg->getUser();
            $primaryAcc = $user?->getPrimaryRiotLeagueAccount();
            $lolRank = $reg->getLolRank() ?? 'Unranked';

            return [
                'id' => $reg->getId(),
                'user' => [
                    'id' => $user?->getId(),
                    'username' => $user?->getUsername(),
                    'avatar' => $user?->getAvatar(),
                    'avatarUrl' => $user?->getAvatarUrl(),
                    'discordId' => $user?->getDiscordId(),
                ],
                'riotId' => $reg->getRiotId() ?? $primaryAcc?->getRiotId() ?? $user?->getUsername(),
                'region' => $reg->getRegion() ?? $primaryAcc?->getRegion() ?? 'EUW',
                'lolRank' => $lolRank,
                'tierSlug' => $rankResolver->getTierSlug($lolRank),
                'secondaryAccounts' => $reg->getSecondaryAccounts(),
                'isCaptainWilling' => $reg->isCaptainWilling(),
                'checkinStatus' => $reg->getCheckinStatus(),
                'checkedInAt' => $reg->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
                'cost' => $rankResolver->getRegistrationCost($tournament, $reg),
                'customCost' => $canManage ? $reg->getCustomCost() : null,
                'links' => [
                    'opgg' => $reg->getOpggUrl(),
                    'leagueOfGraphs' => $reg->getLeagueofgraphsUrl(),
                    'dpm' => $reg->getDpmUrl(),
                ],
                'accountConflicts' => !$canManage ? [] : (static function () use ($reg, $user, $primaryAcc, $activeAccountsByRiotId, $regIdByUserId): array {
                    $conflicts = [];
                    $ownerId = $user?->getId();
                    $riotIdToCheck = trim((string) ($reg->getRiotId() ?? $primaryAcc?->getRiotId() ?? ''));
                    if ($riotIdToCheck === '') {
                        return [];
                    }
                    $key = mb_strtolower($riotIdToCheck);
                    foreach ($activeAccountsByRiotId[$key] ?? [] as $linkedAcc) {
                        $otherUser = $linkedAcc->getUser();
                        if (!$otherUser || $otherUser->getId() === $ownerId) {
                            continue;
                        }
                        $conflicts[] = [
                            'accountId' => $linkedAcc->getId(),
                            'userId' => $otherUser->getId(),
                            'username' => $otherUser->getUsername(),
                            'discordId' => $otherUser->getDiscordId(),
                            'riotId' => $linkedAcc->getRiotId(),
                            'region' => $linkedAcc->getRegion(),
                            'isPrimary' => $linkedAcc->isPrimary(),
                            'otherRegistrationId' => $regIdByUserId[$otherUser->getId()] ?? null,
                        ];
                    }
                    return $conflicts;
                })(),
                'stats' => self::resolveRegistrationStats($reg, $user, $primaryAcc),
                'registeredAt' => $reg->getRegisteredAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $registrations);

        $confirmedCount = count(array_filter($registrations, static fn (TournamentRegistration $r): bool => $r->getCheckinStatus() === 'confirmed'));
        $standbyCount = count(array_filter($registrations, static fn (TournamentRegistration $r): bool => $r->getCheckinStatus() === 'standby'));
        $pendingCount = max(0, count($registrations) - $confirmedCount - $standbyCount);

        return $this->json([
            'tournament' => [
                'id' => $tournament->getId(),
                'name' => $tournament->getName(),
                'format' => $tournament->getFormat() ?? '5v5',
                'status' => $tournament->getStatus() ?? 'registration',
                'draftLobbyPhase' => $tournament->getDraftLobbyPhase(),
                'checkinOpensAt' => $tournament->getCheckinOpensAt()?->format(\DateTimeInterface::ATOM),
                'checkinDeadline' => $tournament->getCheckinDeadline()?->format(\DateTimeInterface::ATOM),
                'checkinStats' => [
                    'total' => count($registrations),
                    'confirmed' => $confirmedCount,
                    'pending' => $pendingCount,
                    'standby' => $standbyCount,
                ],
                'bannerUrl' => $tournament->getBannerUrl(),
                'maxTeams' => $tournament->getMaxTeams(),
                'draftMode' => $tournament->getDraftMode(),
                'teamBudget' => $tournament->getTeamBudget() ?? 30,
                'rankCosts' => array_merge(RankTierResolver::DEFAULT_RANK_COSTS, $tournament->getRankCosts() ?? []),
                'canManage' => $canManage,
            ],
            'totalRegistrations' => count($data),
            'registrations' => $data,
        ]);
    }

    #[Route('/{id}/co-organizers/candidates', name: 'api_tournaments_coorg_candidates', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function searchCoOrganizerCandidates(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['code' => 'TOURNAMENT_NOT_FOUND', 'error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['code' => 'FORBIDDEN', 'error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $query = mb_strtolower(trim((string) $request->query->get('q', '')));
        if (mb_strlen($query) < 2) {
            return $this->json([]);
        }

        $excludedIds = [];
        if ($tournament->getCreatedBy()?->getId() !== null) {
            $excludedIds[] = $tournament->getCreatedBy()->getId();
        }
        foreach ($tournament->getCoOrganizers() as $co) {
            if ($co->getId() !== null) {
                $excludedIds[] = $co->getId();
            }
        }

        $allUsers = $em->getRepository(User::class)->findBy([], ['username' => 'ASC']);
        $matches = [];

        foreach ($allUsers as $candidate) {
            if ($candidate->getId() === null || in_array($candidate->getId(), $excludedIds, true)) {
                continue;
            }
            if (str_starts_with((string) $candidate->getDiscordId(), 'dev_bot_')) {
                continue;
            }

            $matched = str_contains(mb_strtolower((string) $candidate->getUsername()), $query)
                || str_contains(mb_strtolower((string) $candidate->getDiscordUsername()), $query)
                || str_contains(mb_strtolower((string) $candidate->getDiscordId()), $query);

            if (!$matched) {
                foreach ($candidate->getRiotLeagueAccounts() as $acc) {
                    if (!$acc->isUnlinked() && str_contains(mb_strtolower((string) $acc->getRiotId()), $query)) {
                        $matched = true;
                        break;
                    }
                }
            }

            if ($matched) {
                $matches[] = $this->serializeBriefUser($candidate);
                if (count($matches) >= 12) {
                    break;
                }
            }
        }

        return $this->json($matches);
    }

    #[Route('/{id}/co-organizers', name: 'api_tournaments_coorg_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addCoOrganizer(
        int $id,
        Request $request,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['code' => 'TOURNAMENT_NOT_FOUND', 'error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['code' => 'FORBIDDEN', 'error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $targetUserId = (int) ($payload['userId'] ?? 0);
        $targetUser = $targetUserId > 0 ? $em->getRepository(User::class)->find($targetUserId) : null;

        if (!$targetUser || str_starts_with((string) $targetUser->getDiscordId(), 'dev_bot_')) {
            return $this->json(['code' => 'USER_NOT_FOUND', 'error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        if ($tournament->getCreatedBy()?->getId() === $targetUser->getId()) {
            return $this->json(['code' => 'ALREADY_TOURNAMENT_OWNER', 'error' => 'Creator already manages this tournament'], Response::HTTP_BAD_REQUEST);
        }

        $tournament->addCoOrganizer($targetUser);
        $em->flush();
        $eventPublisher->publishTournamentChanged($id, 'co_organizers_updated');

        return $this->json([
            'coOrganizers' => array_values(array_map(
                fn (User $co): array => $this->serializeBriefUser($co),
                $tournament->getCoOrganizers()->toArray()
            )),
        ]);
    }

    #[Route('/{id}/co-organizers/{userId}', name: 'api_tournaments_coorg_remove', methods: ['DELETE'], requirements: ['id' => '\d+', 'userId' => '\d+'])]
    public function removeCoOrganizer(
        int $id,
        int $userId,
        TournamentRepository $tournamentRepository,
        EntityManagerInterface $em,
        TournamentEventPublisher $eventPublisher,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);
        if (!$tournament) {
            return $this->json(['code' => 'TOURNAMENT_NOT_FOUND', 'error' => 'Tournament not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$user || !$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['code' => 'FORBIDDEN', 'error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = $em->getRepository(User::class)->find($userId);
        if ($targetUser) {
            $tournament->removeCoOrganizer($targetUser);
            $em->flush();
            $eventPublisher->publishTournamentChanged($id, 'co_organizers_updated');
        }

        return $this->json([
            'coOrganizers' => array_values(array_map(
                fn (User $co): array => $this->serializeBriefUser($co),
                $tournament->getCoOrganizers()->toArray()
            )),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeBriefUser(User $u): array
    {
        return [
            'id' => $u->getId(),
            'username' => $u->getUsername(),
            'discordUsername' => $u->getDiscordUsername() ?? $u->getUsername(),
            'avatarUrl' => $u->getAvatarUrl(),
            'primaryRiotId' => $u->getPrimaryRiotLeagueAccount()?->getRiotId(),
        ];
    }

    private function parseDateTime(mixed $value, string $field): ?\DateTime
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw new BadRequestHttpException(sprintf('Invalid date format for field "%s"', $field));
        }

        try {
            return new \DateTime($value);
        } catch (\Throwable) {
            throw new BadRequestHttpException(sprintf('Invalid date format for field "%s"', $field));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolveRegistrationStats(
        \App\Entity\TournamentRegistration $reg,
        ?\App\Entity\User $user,
        ?\App\Entity\UserRiotLeagueAccount $primaryAcc,
    ): ?array {
        $targetAcc = $primaryAcc;
        $regRiotId = $reg->getRiotId();

        if ($regRiotId !== null && $user !== null) {
            foreach ($user->getRiotLeagueAccounts() as $acc) {
                if (!$acc->isUnlinked() && strcasecmp($acc->getRiotId(), $regRiotId) === 0) {
                    $targetAcc = $acc;
                    break;
                }
            }
        }

        $rawStats = $targetAcc?->getStatsJson();
        $stats = is_string($rawStats) ? json_decode($rawStats, true) : $rawStats;
        if (!is_array($stats)) {
            return null;
        }

        unset($stats['cachedMatches']);

        return $stats;
    }
}
