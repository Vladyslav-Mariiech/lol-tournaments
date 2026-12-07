<?php

namespace App\Controller;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Service\League\RankTierResolver;
use App\Service\TournamentRegistrationService;
use Doctrine\ORM\EntityManagerInterface;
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

        $data = array_map(static function (Tournament $t) use ($registrationRepository, $user): array {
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
            return $this->json(['error' => 'Турнир не найден'], Response::HTTP_NOT_FOUND);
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
                    'links' => [
                        'opgg' => $reg->getOpggUrl(),
                        'leagueOfGraphs' => $reg->getLeagueofgraphsUrl(),
                        'dpm' => $reg->getDpmUrl(),
                    ],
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

        return $this->json([
            'id' => $tournament->getId(),
            'name' => $tournament->getName(),
            'format' => $tournament->getFormat(),
            'status' => $tournament->getStatus(),
            'maxTeams' => $tournament->getMaxTeams(),
            'registeredTeams' => $totalRegistered,
            'ratingAdjustmentDate' => $tournament->getRatingAdjustmentDate()?->format('Y-m-d H:i'),
            'draftDate' => $tournament->getDraftDate()?->format('Y-m-d H:i'),
            'startDate' => $tournament->getStartDate()?->format('Y-m-d H:i'),
            'bannerUrl' => $tournament->getBannerUrl(),
            'draftMode' => $tournament->getDraftMode(),
            'teamBudget' => $tournament->getTeamBudget(),
            'isRegistered' => count($myRegistrations) > 0,
            'myRegistrations' => $myRegistrations,
            'myTeam' => $myTeam,
        ]);
    }

    #[Route('/upload-banner', name: 'api_tournaments_upload_banner', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function uploadBanner(Request $request): JsonResponse
    {
        try {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                return $this->json(['error' => 'Файл изображения не передан (возможно, превышен post_max_size)'], Response::HTTP_BAD_REQUEST);
            }
            if (!$file->isValid()) {
                return $this->json(['error' => 'Ошибка загрузки: ' . $file->getErrorMessage()], Response::HTTP_BAD_REQUEST);
            }

            if ($file->getSize() > 8 * 1024 * 1024) {
                return $this->json(['error' => 'Максимальный размер изображения — 8 МБ'], Response::HTTP_BAD_REQUEST);
            }

            $imageInfo = @getimagesize($file->getPathname());
            $typeMap = [
                \IMAGETYPE_JPEG => 'jpg',
                \IMAGETYPE_PNG => 'png',
                \IMAGETYPE_WEBP => 'webp',
            ];

            if ($imageInfo === false || !isset($typeMap[$imageInfo[2]])) {
                return $this->json(['error' => 'Поддерживаются только PNG, JPG и WebP'], Response::HTTP_BAD_REQUEST);
            }

            $projectDir = (string) $this->getParameter('kernel.project_dir');
            $uploadDir = $projectDir . '/public/uploads/tournaments';
            if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                return $this->json(['error' => 'Нет прав на создание директории public/uploads/tournaments'], Response::HTTP_INTERNAL_SERVER_ERROR);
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
            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('', name: 'api_tournaments_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);

        if (empty($payload['name'])) {
            return $this->json(['error' => 'Название турнира обязательно'], Response::HTTP_BAD_REQUEST);
        }

        $tournament = new Tournament();
        $tournament->setName($payload['name']);
        $tournament->setFormat($payload['format'] ?? '5v5');
        $tournament->setMaxTeams((int) ($payload['maxTeams'] ?? 16));

        if (!empty($payload['ratingAdjustmentDate'])) {
            $tournament->setRatingAdjustmentDate(new \DateTime($payload['ratingAdjustmentDate']));
        }

        if (!empty($payload['draftDate'])) {
            $tournament->setDraftDate(new \DateTime($payload['draftDate']));
        }

        if (!empty($payload['startDate'])) {
            $tournament->setStartDate(new \DateTime($payload['startDate']));
        }

        $bannerUrl = isset($payload['bannerUrl']) ? trim((string) $payload['bannerUrl']) : '';
        if ($bannerUrl !== '') {
            $tournament->setBannerUrl(mb_substr($bannerUrl, 0, 512));
        }

        $em->persist($tournament);
        $em->flush();

        return $this->json([
            'message' => 'Турнир успешно создан',
            'id' => $tournament->getId(),
        ], Response::HTTP_CREATED);
    }

    #[Route('/{id}/register', name: 'api_tournaments_register', methods: ['POST'])]
    public function register(
        int $id,
        Request $request,
        TournamentRegistrationService $registrationService,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode($request->getContent(), true) ?? [];

        try {
            $registrations = $registrationService->registerUser($user, $id, $payload);

            return $this->json([
                'message' => 'Вы успешно зарегистрированы на турнир!',
                'totalRegistered' => count($registrations),
            ], Response::HTTP_CREATED);
        } catch (NotFoundHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/{id}/my-registrations/{regId}/captain', name: 'api_tournaments_toggle_my_captain', methods: ['PATCH'])]
    public function toggleMyCaptain(
        int $id,
        int $regId,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $reg = $em->getRepository(TournamentRegistration::class)->find($regId);
        if (!$reg || $reg->getTournament()?->getId() !== $id || $reg->getUser()?->getId() !== $user->getId()) {
            return $this->json(['error' => 'Заявка не найдена'], Response::HTTP_NOT_FOUND);
        }

        if ($reg->getTournament()->getStatus() !== 'registration') {
            return $this->json(['error' => 'Регистрация уже закрыта'], Response::HTTP_BAD_REQUEST);
        }

        $reg->setIsCaptainWilling(!$reg->isCaptainWilling());
        $em->flush();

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
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $reg = $em->getRepository(TournamentRegistration::class)->find($regId);
        if (!$reg || $reg->getTournament()?->getId() !== $id || $reg->getUser()?->getId() !== $user->getId()) {
            return $this->json(['error' => 'Заявка не найдена'], Response::HTTP_NOT_FOUND);
        }

        if ($reg->getTournament()->getStatus() !== 'registration') {
            return $this->json(['error' => 'Нельзя отозвать заявку после старта драфта'], Response::HTTP_BAD_REQUEST);
        }

        $em->remove($reg);
        $em->flush();

        return $this->json(['deleted' => true]);
    }

    #[Route('/{id}/registrations', name: 'app_admin_tournament_registrations', methods: ['GET'])]
    public function getRegistrations(
        int $id,
        TournamentRepository $tournamentRepository,
        TournamentRegistrationRepository $registrationRepository,
        RankTierResolver $rankResolver,
    ): JsonResponse {
        $tournament = $tournamentRepository->find($id);

        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], Response::HTTP_NOT_FOUND);
        }

        $registrations = $registrationRepository->findBy(
            ['tournament' => $tournament],
            ['registeredAt' => 'ASC']
        );

        $data = array_map(static function (TournamentRegistration $reg) use ($rankResolver): array {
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
                'links' => [
                    'opgg' => $reg->getOpggUrl(),
                    'leagueOfGraphs' => $reg->getLeagueofgraphsUrl(),
                    'dpm' => $reg->getDpmUrl(),
                ],
                'registeredAt' => $reg->getRegisteredAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $registrations);

        return $this->json([
            'tournament' => [
                'id' => $tournament->getId(),
                'name' => $tournament->getName(),
                'maxTeams' => $tournament->getMaxTeams(),
            ],
            'totalRegistrations' => count($data),
            'registrations' => $data,
        ]);
    }
}
