<?php

namespace App\Controller;

use App\Entity\AccountAuditLog;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Service\Achievement\AchievementService;
use App\Service\DraftService;
use App\Service\League\RankTierResolver;
use App\Service\Riot\RiotAccountStatsSyncService;
use App\Service\UserAccountService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/user')]
class UserController extends AbstractController
{
    private const ALLOWED_ROLES = ['TOP', 'JUNGLE', 'MIDDLE', 'BOTTOM', 'UTILITY'];
    private const ALLOWED_GLASS_MODES = ['transparent', 'standard', 'solid'];
    private const SYNC_COOLDOWN_SECONDS = 60;

    #[Route('/profile', name: 'api_user_profile_get', methods: ['GET'])]
    public function getProfile(
        RankTierResolver $rankResolver,
        AchievementService $achievementService,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $accounts = $this->serializeAccounts($user, $rankResolver);

        $auditLogs = $em->getRepository(AccountAuditLog::class)->findBy(
            ['user' => $user],
            ['createdAt' => 'DESC'],
            25,
        );

        $serializedLogs = array_map(static fn (AccountAuditLog $log): array => [
            'id' => $log->getId(),
            'action' => $log->getAction(),
            'details' => $log->getDetails() ?? [],
            'createdAt' => $log->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ], $auditLogs);

        $registrations = $em->getRepository(TournamentRegistration::class)->findBy(
            ['user' => $user],
            ['registeredAt' => 'DESC'],
            20,
        );

        $serializedRegistrations = array_map(static function (TournamentRegistration $reg): array {
            $t = $reg->getTournament();
            return [
                'id' => $reg->getId(),
                'tournamentId' => $t?->getId(),
                'tournamentName' => $t?->getName(),
                'tournamentStatus' => $t?->getStatus(),
                'tournamentFormat' => $t?->getFormat(),
                'tournamentStartDate' => $t?->getStartDate()?->format(\DateTimeInterface::ATOM),
                'riotId' => $reg->getRiotId(),
                'region' => $reg->getRegion(),
                'lolRank' => $reg->getLolRank(),
                'isCaptainWilling' => $reg->isCaptainWilling(),
                'registeredAt' => $reg->getRegisteredAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $registrations);

        return $this->json([
            'profile' => [
                'id' => $user->getId(),
                'discordId' => $user->getDiscordId(),
            'discordUsername' => $user->getDiscordUsername() ?? $user->getUsername(),
                'username' => $user->getUsername(),
                'avatar' => $user->getAvatar(),
                'avatarUrl' => $user->getAvatarUrl(),
                'roles' => $user->getRoles(),
                'profileBackground' => $user->getProfileBackground(),
                'profileGlassOpacity' => $user->getProfileGlassOpacity(),
                'draftAvatarMode' => $user->getDraftAvatarMode(),
                'draftCardSkin' => $user->getDraftCardSkin(),
                'preferredRoles' => $user->getPreferredRoles(),
                'championTierList' => $user->getChampionTierList(),
                'bio' => $user->getBio(),
                'createdAt' => $user->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ],
            'accounts' => $accounts,
            'achievements' => $achievementService->getUserAchievementsSummary($user),
            'auditLogs' => $serializedLogs,
            'registrations' => $serializedRegistrations,
        ]);
    }

    #[Route('/profile', name: 'api_user_profile_update', methods: ['PATCH'])]
    public function updateProfile(
        Request $request,
        EntityManagerInterface $em,
        DraftService $draftService,
        #[CurrentUser] ?User $user,
        ?HubInterface $hub = null,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'Некорректный формат запроса'], Response::HTTP_BAD_REQUEST);
        }

        $prevDraftAvatarMode = $user->getDraftAvatarMode();
        $prevDraftCardSkin = $user->getDraftCardSkin();

        if (array_key_exists('username', $payload)) {
            $newUsername = trim((string) ($payload['username'] ?? ''));
            if (mb_strlen($newUsername) < 2 || mb_strlen($newUsername) > 32) {
                return $this->json(['error' => 'Никнейм должен содержать от 2 до 32 символов'], Response::HTTP_BAD_REQUEST);
            }
            if (!preg_match('/^[\p{L}\p{N}_ .-]+$/u', $newUsername)) {
                return $this->json(['error' => 'Никнейм содержит недопустимые символы'], Response::HTTP_BAD_REQUEST);
            }
            $existingUser = $em->getRepository(\App\Entity\User::class)->findOneBy(['username' => $newUsername]);
            if ($existingUser !== null && $existingUser->getId() !== $user->getId()) {
                return $this->json(['error' => 'Этот никнейм уже занят другим игроком'], Response::HTTP_CONFLICT);
            }
            $user->setUsername($newUsername);
        }

        if (array_key_exists('bio', $payload)) {
            $bio = $payload['bio'] !== null
                ? trim((string) preg_replace('/\s+/u', ' ', (string) $payload['bio']))
                : null;
            if ($bio !== null && mb_strlen($bio) > 120) {
                return $this->json(['error' => 'Описание профиля не должно превышать 120 символов'], Response::HTTP_BAD_REQUEST);
            }
            $user->setBio($bio === '' ? null : $bio);
        }

        if (array_key_exists('preferredRoles', $payload)) {
            if (!is_array($payload['preferredRoles'])) {
                return $this->json(['error' => 'Некорректный список ролей'], Response::HTTP_BAD_REQUEST);
            }
            $filtered = [];
            foreach ($payload['preferredRoles'] as $role) {
                $upper = strtoupper(trim((string) $role));
                if (in_array($upper, self::ALLOWED_ROLES, true) && !in_array($upper, $filtered, true)) {
                    $filtered[] = $upper;
                }
            }
            if (count($filtered) > 2) {
                return $this->json(['error' => 'Можно выбрать не более 2 основных ролей'], Response::HTTP_BAD_REQUEST);
            }
            $user->setPreferredRoles($filtered);
        }

        if (array_key_exists('profileGlassOpacity', $payload)) {
            $glass = trim((string) $payload['profileGlassOpacity']);
            if (!in_array($glass, self::ALLOWED_GLASS_MODES, true)) {
                return $this->json(['error' => 'Некорректный режим прозрачности'], Response::HTTP_BAD_REQUEST);
            }
            $user->setProfileGlassOpacity($glass);
        }

        if (array_key_exists('draftAvatarMode', $payload)) {
            $avatarMode = trim((string) $payload['draftAvatarMode']);
            if (!in_array($avatarMode, ['discord', 'lol_icon'], true)) {
                return $this->json(['error' => 'Некорректный режим аватара для драфта'], Response::HTTP_BAD_REQUEST);
            }
            $user->setDraftAvatarMode($avatarMode);
        }

        if (array_key_exists('draftCardSkin', $payload)) {
            $skin = $payload['draftCardSkin'] !== null ? trim((string) $payload['draftCardSkin']) : null;
            if ($skin === null || $skin === '') {
                $user->setDraftCardSkin(null);
            } elseif (preg_match('/^[A-Za-z0-9]{2,32}_\d{1,3}$/', $skin)) {
                $user->setDraftCardSkin($skin);
            } else {
                return $this->json(['error' => 'Некорректный образ для карточки драфта'], Response::HTTP_BAD_REQUEST);
            }
        }

        if (array_key_exists('championTierList', $payload)) {
            $rawTierList = is_array($payload['championTierList']) ? $payload['championTierList'] : [];
            $normalizedBuilds = [];

            $sanitizeRows = static function (array $rows): array {
                $cleanRows = [];
                foreach (array_slice($rows, 0, 8) as $rIdx => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $champs = [];
                    if (isset($row['champions']) && is_array($row['champions'])) {
                        foreach ($row['champions'] as $c) {
                            if (is_string($c) && $c !== '') {
                                $champs[] = mb_substr($c, 0, 48);
                            }
                        }
                    }
                    $cleanRows[] = [
                        'id' => isset($row['id']) && is_string($row['id']) && $row['id'] !== ''
                            ? mb_substr($row['id'], 0, 48)
                            : 'tier_' . $rIdx,
                        'label' => isset($row['label']) && is_string($row['label']) && trim($row['label']) !== ''
                            ? mb_substr(trim($row['label']), 0, 24)
                            : 'Tier ' . ($rIdx + 1),
                        'color' => isset($row['color']) && is_string($row['color']) && $row['color'] !== ''
                            ? mb_substr($row['color'], 0, 24)
                            : '#ff7f7f',
                        'champions' => array_values(array_unique($champs)),
                    ];
                }
                return $cleanRows;
            };

            $first = $rawTierList[0] ?? null;
            if (is_array($first) && array_key_exists('rows', $first)) {
                foreach (array_slice($rawTierList, 0, 6) as $bIdx => $build) {
                    if (!is_array($build)) {
                        continue;
                    }
                    $normalizedBuilds[] = [
                        'id' => isset($build['id']) && is_string($build['id']) && $build['id'] !== ''
                            ? mb_substr($build['id'], 0, 48)
                            : 'build_' . $bIdx,
                        'name' => isset($build['name']) && is_string($build['name']) && trim($build['name']) !== ''
                            ? mb_substr(trim($build['name']), 0, 32)
                            : 'Пул #' . ($bIdx + 1),
                        'isDefault' => (bool) ($build['isDefault'] ?? false),
                        'rows' => $sanitizeRows(is_array($build['rows'] ?? null) ? $build['rows'] : []),
                    ];
                }
                if (count($normalizedBuilds) > 0) {
                    $hasDefault = false;
                    foreach ($normalizedBuilds as &$b) {
                        if ($b['isDefault'] && !$hasDefault) {
                            $hasDefault = true;
                        } else {
                            $b['isDefault'] = false;
                        }
                    }
                    unset($b);
                    if (!$hasDefault) {
                        $normalizedBuilds[0]['isDefault'] = true;
                    }
                }
            } elseif (count($rawTierList) > 0) {
                $normalizedBuilds[] = [
                    'id' => 'build_default',
                    'name' => 'Основной пул',
                    'isDefault' => true,
                    'rows' => $sanitizeRows($rawTierList),
                ];
            }

            $user->setChampionTierList($normalizedBuilds);
        }

        if (array_key_exists('profileBackground', $payload)) {
            $bg = $payload['profileBackground'] !== null ? trim((string) $payload['profileBackground']) : null;
            $oldBg = $user->getProfileBackground();

            if ($bg === null || $bg === '') {
                $this->removeLocalBackgroundFile($oldBg);
                $user->setProfileBackground(null);
            } elseif (preg_match('/^preset:[A-Za-z0-9_]{2,48}$/', $bg)) {
                if ($oldBg !== $bg) {
                    $this->removeLocalBackgroundFile($oldBg);
                }
                $user->setProfileBackground($bg);
            } elseif (str_starts_with($bg, '/uploads/backgrounds/') && $bg === $oldBg) {
                // Оставляем текущий загруженный файл без изменений
            } else {
                return $this->json(['error' => 'Некорректное значение заднего фона'], Response::HTTP_BAD_REQUEST);
            }
        }

        $em->flush();

        $draftCardChanged = $prevDraftAvatarMode !== $user->getDraftAvatarMode()
            || $prevDraftCardSkin !== $user->getDraftCardSkin();

        if ($draftCardChanged && $hub !== null) {
            $this->publishDraftCardUpdates($em, $draftService, $hub, $user);
        }

        return $this->json([
            'message' => 'Настройки профиля сохранены',
            'profile' => [
                'username' => $user->getUsername(),
                'discordUsername' => $user->getDiscordUsername() ?? $user->getUsername(),
                'profileBackground' => $user->getProfileBackground(),
                'profileGlassOpacity' => $user->getProfileGlassOpacity(),
                'draftAvatarMode' => $user->getDraftAvatarMode(),
                'draftCardSkin' => $user->getDraftCardSkin(),
                'preferredRoles' => $user->getPreferredRoles(),
                'championTierList' => $user->getChampionTierList(),
                'bio' => $user->getBio(),
            ],
        ]);
    }

    #[Route('/profile/background', name: 'api_user_profile_background_upload', methods: ['POST'])]
    public function uploadBackground(
        Request $request,
        EntityManagerInterface $em,
        LoggerInterface $logger,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        /** @var UploadedFile|null $file */
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'Файл изображения не передан'], Response::HTTP_BAD_REQUEST);
        }
        if (!$file->isValid()) {
            return $this->json(['error' => 'Ошибка загрузки файла: ' . $file->getErrorMessage()], Response::HTTP_BAD_REQUEST);
        }

        if ($file->getSize() !== false && $file->getSize() > 5 * 1024 * 1024) {
            return $this->json(['error' => 'Максимальный размер файла — 5 МБ'], Response::HTTP_BAD_REQUEST);
        }

        $imageInfo = @getimagesize($file->getPathname());
        $typeMap = [
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
        ];

        if ($imageInfo === false || !isset($typeMap[$imageInfo[2]])) {
            return $this->json(['error' => 'Поддерживаются только PNG, JPG и WebP'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $projectDir = (string) $this->getParameter('kernel.project_dir');
            $uploadDir = $projectDir . '/public/uploads/backgrounds';
            if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                return $this->json(['error' => 'Не удалось подготовить директорию загрузок'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $baseName = bin2hex(random_bytes(12));
            $publicUrl = null;

            if (function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
                $raw = file_get_contents($file->getPathname());
                $src = $raw !== false ? @imagecreatefromstring($raw) : false;
                if ($src !== false) {
                    $width = imagesx($src);
                    $height = imagesy($src);
                    if ($width > 1920) {
                        $newWidth = 1920;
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
                    if (@imagewebp($src, $uploadDir . '/' . $filename, 85)) {
                        $publicUrl = '/uploads/backgrounds/' . $filename;
                    }
                    imagedestroy($src);
                }
            }

            if ($publicUrl === null) {
                $filename = $baseName . '.' . $typeMap[$imageInfo[2]];
                $file->move($uploadDir, $filename);
                $publicUrl = '/uploads/backgrounds/' . $filename;
            }

            $oldBg = $user->getProfileBackground();
            $user->setProfileBackground($publicUrl);
            $em->flush();
            $this->removeLocalBackgroundFile($oldBg);

            return $this->json([
                'message' => 'Фон профиля обновлён',
                'profileBackground' => $publicUrl,
            ], Response::HTTP_CREATED);
        } catch (\Throwable $e) {
            $logger->error('Failed to upload profile background', ['exception' => $e]);
            return $this->json(['error' => 'Ошибка при сохранении изображения'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/accounts', name: 'api_user_accounts', methods: ['GET'])]
    public function getAccounts(
        RankTierResolver $rankResolver,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'accounts' => $this->serializeAccounts($user, $rankResolver),
        ]);
    }

    #[Route('/accounts/link', name: 'api_user_accounts_link', methods: ['POST'])]
    public function linkAccount(
        Request $request,
        UserAccountService $accountService,
        RankTierResolver $rankResolver,
        RiotAccountStatsSyncService $statsSyncService,
        EntityManagerInterface $em,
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

            if ($account->getId() !== null && !$statsSyncService->hasPopulatedStats($account->getStatsJson())) {
                try {
                    $statsSyncService->syncAccountById($account->getId());
                    $em->refresh($account);
                } catch (\Throwable) {
                    // Не блокируем привязку аккаунта при временной недоступности Riot API
                }
            }

            return $this->json([
                'message' => 'Аккаунт успешно привязан',
                'account' => $this->serializeSingleAccount($account, $rankResolver),
            ], Response::HTTP_CREATED);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/accounts/{id}/sync', name: 'api_user_accounts_sync', methods: ['POST'])]
    public function syncAccountStats(
        int $id,
        RiotAccountStatsSyncService $statsSyncService,
        UserAccountService $accountService,
        RankTierResolver $rankResolver,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Необходимо авторизоваться'], Response::HTTP_UNAUTHORIZED);
        }

        $account = $em->getRepository(UserRiotLeagueAccount::class)->find($id);
        if (!$account || $account->getUser()?->getId() !== $user->getId() || $account->isUnlinked()) {
            return $this->json(['error' => 'Аккаунт не найден'], Response::HTTP_NOT_FOUND);
        }

        $lastUpdated = $account->getStatsUpdatedAt();
        if ($lastUpdated !== null) {
            $elapsed = time() - $lastUpdated->getTimestamp();
            if ($elapsed < self::SYNC_COOLDOWN_SECONDS) {
                $wait = self::SYNC_COOLDOWN_SECONDS - $elapsed;
                return $this->json([
                    'error' => sprintf('Подождите %d сек. перед повторным обновлением', $wait),
                    'retryAfter' => $wait,
                ], Response::HTTP_TOO_MANY_REQUESTS);
            }
        }

        try {
            $statsSyncService->syncAccountById($id);
            $em->refresh($account);
            $accountService->recordRankSync($user, $account);

            return $this->json([
                'message' => 'Статистика и ранг обновлены',
                'account' => $this->serializeSingleAccount($account, $rankResolver),
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Не удалось обновить данные из Riot API: ' . $e->getMessage(),
            ], Response::HTTP_BAD_GATEWAY);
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

    /**
     * @param array<mixed> $rawTiers
     * @return list<array{id: string, label: string, color: string, champions: list<string>}>
     */
    private function sanitizeTierList(array $rawTiers): array
    {
        $result = [];
        $usedIds = [];

        foreach (array_slice($rawTiers, 0, 8) as $idx => $tier) {
            if (!is_array($tier)) {
                continue;
            }

            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($tier['id'] ?? ''));
            if ($id === '' || isset($usedIds[$id])) {
                $id = 'tier_' . ($idx + 1) . '_' . bin2hex(random_bytes(2));
            }
            $usedIds[$id] = true;

            $label = trim((string) ($tier['label'] ?? ''));
            if ($label === '') {
                $label = 'Tier ' . ($idx + 1);
            }
            $label = mb_substr($label, 0, 24);

            $color = trim((string) ($tier['color'] ?? '#ff7f7f'));
            if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
                $color = '#ff7f7f';
            }

            $champions = [];
            if (is_array($tier['champions'] ?? null)) {
                foreach ($tier['champions'] as $champId) {
                    $cleanChamp = trim((string) $champId);
                    if (
                        preg_match('/^[A-Za-z0-9_]{1,32}$/', $cleanChamp)
                        && !in_array($cleanChamp, $champions, true)
                    ) {
                        $champions[] = $cleanChamp;
                    }
                    if (count($champions) >= 30) {
                        break;
                    }
                }
            }

            $result[] = [
                'id' => $id,
                'label' => $label,
                'color' => $color,
                'champions' => $champions,
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeAccounts(User $user, RankTierResolver $rankResolver): array
    {
        $list = [];
        foreach ($user->getRiotLeagueAccounts() as $acc) {
            if ($acc->isUnlinked()) {
                continue;
            }
            $list[] = $this->serializeSingleAccount($acc, $rankResolver);
        }

        usort($list, static fn (array $a, array $b): int => ($b['isPrimary'] <=> $a['isPrimary']) ?: ($a['id'] <=> $b['id']));

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSingleAccount(UserRiotLeagueAccount $acc, RankTierResolver $rankResolver): array
    {
        $rawStats = $acc->getStatsJson();
        if (is_array($rawStats)) {
            unset($rawStats['cachedMatches']);
        }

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
            'statsJson' => $rawStats,
            'statsUpdatedAt' => $acc->getStatsUpdatedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $acc->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function removeLocalBackgroundFile(?string $path): void
    {
        if (!$path || !str_starts_with($path, '/uploads/backgrounds/')) {
            return;
        }

        $filename = basename($path);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return;
        }

        $projectDir = (string) $this->getParameter('kernel.project_dir');
        $fullPath = $projectDir . '/public/uploads/backgrounds/' . $filename;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function publishDraftCardUpdates(
        EntityManagerInterface $em,
        DraftService $draftService,
        HubInterface $hub,
        User $user,
    ): void {
        $registrations = $em->getRepository(TournamentRegistration::class)->findBy(['user' => $user]);
        $notifiedTournamentIds = [];

        foreach ($registrations as $reg) {
            $tournament = $reg->getTournament();
            $tournamentId = $tournament?->getId();
            if ($tournament === null || $tournamentId === null || isset($notifiedTournamentIds[$tournamentId])) {
                continue;
            }
            if (!in_array($tournament->getStatus(), ['registration', 'draft', 'active'], true)) {
                continue;
            }
            $notifiedTournamentIds[$tournamentId] = true;

            try {
                $state = $draftService->buildState($tournament);
                $hub->publish(new Update(
                    sprintf('/tournaments/%d/draft', $tournamentId),
                    json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                ));
            } catch (\Throwable) {
                // Не блокируем сохранение профиля при недоступности Mercure
            }
        }
    }
}
