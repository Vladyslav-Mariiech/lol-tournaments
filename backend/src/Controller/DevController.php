<?php

namespace App\Controller;

use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

class DevController extends AbstractController
{
    private const BOT_PREFIX = 'dev_bot_';

    private const NICK_POOL = [
        'ShadowKunai', 'NeonValkyrie', 'CrimsonFox', 'AkaliBlade', 'RiftPhantom',
        'KdaReverb', 'VoidStalker', 'ObsidianEdge', 'VelvetShroud', 'AstraPulse',
        'Nightfall', 'ZenithDash', 'EchoStrike', 'SylasChain', 'LunarWhisper',
        'KuroKage', 'ViperVenom', 'FrostBite', 'SolarFlare', 'PhantomStep',
        'RogueTempo', 'ArcaneSpark', 'SteelLotus', 'DuskReaper', 'CyberWraith',
    ];

    private const REGIONS = ['EUW', 'RU', 'EUNE'];

    private const RANK_PRESETS = [
        'mixed' => [
            'Silver II (45 LP)', 'Silver I (78 LP)',
            'Gold IV (12 LP)', 'Gold III (54 LP)', 'Gold II (81 LP)', 'Gold I (33 LP)',
            'Platinum IV (19 LP)', 'Platinum III (67 LP)', 'Platinum II (40 LP)', 'Platinum I (88 LP)',
            'Emerald IV (25 LP)', 'Emerald III (60 LP)', 'Emerald II (74 LP)',
            'Diamond IV (15 LP)', 'Diamond III (52 LP)',
        ],
        'high_elo' => [
            'Emerald II (64 LP)', 'Emerald I (89 LP)',
            'Diamond IV (22 LP)', 'Diamond III (48 LP)', 'Diamond II (71 LP)', 'Diamond I (93 LP)',
            'Master (140 LP)', 'Master (310 LP)', 'Grandmaster (520 LP)', 'Challenger (840 LP)',
        ],
        'random' => [
            'Iron I (50 LP)', 'Bronze II (34 LP)', 'Silver III (61 LP)', 'Gold II (44 LP)',
            'Platinum I (72 LP)', 'Emerald III (29 LP)', 'Diamond II (65 LP)', 'Master (180 LP)',
        ],
    ];

    #[Route('/api/dev/toggle-admin', name: 'app_dev_toggle_admin', methods: ['POST'])]
    public function toggleAdmin(
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        TokenStorageInterface $tokenStorage,
    ): JsonResponse {
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return $this->json(['error' => 'Доступно только в dev-режиме'], 403);
        }

        if (!$user) {
            return $this->json(['error' => 'Пользователь не авторизован'], 401);
        }

        $roles = $user->getRoles();

        if (in_array('ROLE_ADMIN', $roles, true)) {
            $roles = array_values(array_filter(
                $roles,
                static fn (string $r): bool => $r !== 'ROLE_ADMIN' && $r !== 'ROLE_USER'
            ));
            $isAdminNow = false;
        } else {
            $roles = array_values(array_unique([...$roles, 'ROLE_ADMIN']));
            $isAdminNow = true;
        }

        $user->setRoles($roles);
        $em->flush();

        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $tokenStorage->setToken($token);

        return $this->json([
            'message' => $isAdminNow ? 'Права ROLE_ADMIN выданы' : 'Права ROLE_ADMIN сняты',
            'isAdmin' => $isAdminNow,
            'roles' => $user->getRoles(),
        ]);
    }

    #[Route('/api/dev/tournaments/{id}/seed-players', name: 'app_dev_seed_players', methods: ['POST'])]
    public function seedPlayers(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
    ): JsonResponse {
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return $this->json(['error' => 'Доступно только в dev-режиме'], 403);
        }

        if (!$user || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return $this->json(['error' => 'Требуются права администратора'], 403);
        }

        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $fillToMax = (bool) ($payload['fillToMax'] ?? false);
        $preset = (string) ($payload['preset'] ?? 'mixed');
        $rankPool = self::RANK_PRESETS[$preset] ?? self::RANK_PRESETS['mixed'];

        $regRepo = $em->getRepository(TournamentRegistration::class);
        $currentCount = $regRepo->count(['tournament' => $tournament]);
        $maxTeams = $tournament->getMaxTeams() ?? 16;

        $toCreate = $fillToMax
            ? max(0, $maxTeams - $currentCount)
            : max(1, min(64, (int) ($payload['count'] ?? 5)));

        if ($toCreate === 0) {
            return $this->json([
                'message' => 'Турнир уже заполнен до лимита',
                'created' => 0,
            ]);
        }

        for ($i = 0; $i < $toCreate; $i++) {
            $baseNick = self::NICK_POOL[array_rand(self::NICK_POOL)];
            $suffix = random_int(10, 99);
            $gameName = $baseNick . $suffix;
            $region = self::REGIONS[array_rand(self::REGIONS)];
            $tagLine = $region === 'RU' ? 'RU1' : ($region === 'EUW' ? 'EUW' : 'EUNE');
            $riotId = $gameName . '#' . $tagLine;
            $encodedSummoner = rawurlencode($gameName . '-' . $tagLine);
            $rank = $rankPool[array_rand($rankPool)];

            $isHighTier = str_starts_with($rank, 'Diamond')
                || str_starts_with($rank, 'Master')
                || str_starts_with($rank, 'Grandmaster')
                || str_starts_with($rank, 'Challenger')
                || str_starts_with($rank, 'Emerald');
            $captainWilling = $isHighTier ? (random_int(1, 100) <= 45) : (random_int(1, 100) <= 18);

            $botUser = new User();
            $botUser->setDiscordId(self::BOT_PREFIX . bin2hex(random_bytes(6)));
            $botUser->setUsername($riotId);
            $botUser->setAvatar(null);
            $em->persist($botUser);

            $primaryAccount = new UserRiotLeagueAccount();
            $primaryAccount->setUser($botUser);
            $primaryAccount->setPuuid('dev-puuid-' . bin2hex(random_bytes(12)));
            $primaryAccount->setGameName($gameName);
            $primaryAccount->setTagLine($tagLine);
            $primaryAccount->setRegion($region);
            $primaryAccount->setLolRank($rank);
            $primaryAccount->setIsPrimary(true);
            $em->persist($primaryAccount);

            // ~35% ботов получают 1-2 дополнительных аккаунта (твинка) для проверки отображения в UI
            $secondaryList = [];
            if (random_int(1, 100) <= 35) {
                $altCount = random_int(1, 2);
                for ($a = 0; $a < $altCount; $a++) {
                    $altName = self::NICK_POOL[array_rand(self::NICK_POOL)] . random_int(10, 99);
                    $altRegion = self::REGIONS[array_rand(self::REGIONS)];
                    $altTag = $altRegion === 'RU' ? 'RU1' : ($altRegion === 'EUW' ? 'EUW' : 'EUNE');
                    $altRank = $rankPool[array_rand($rankPool)];

                    $altAcc = new UserRiotLeagueAccount();
                    $altAcc->setUser($botUser);
                    $altAcc->setPuuid('dev-puuid-' . bin2hex(random_bytes(12)));
                    $altAcc->setGameName($altName);
                    $altAcc->setTagLine($altTag);
                    $altAcc->setRegion($altRegion);
                    $altAcc->setLolRank($altRank);
                    $altAcc->setIsPrimary(false);
                    $em->persist($altAcc);

                    $secondaryList[] = [
                        'riotId' => $altName . '#' . $altTag,
                        'region' => $altRegion,
                        'lolRank' => $altRank,
                    ];
                }
            }

            $registration = new TournamentRegistration();
            $registration->setTournament($tournament);
            $registration->setUser($botUser);
            $registration->setRiotId($riotId);
            $registration->setRegion($region);
            $registration->setLolRank($rank);
            $registration->setSecondaryAccounts($secondaryList);
            $registration->setIsCaptainWilling($captainWilling);
            $registration->setOpggUrl(sprintf('https://www.op.gg/summoners/%s/%s', strtolower($region), $encodedSummoner));
            $registration->setLeagueofgraphsUrl(sprintf('https://www.leagueofgraphs.com/summoner/%s/%s', strtolower($region), $encodedSummoner));
            $registration->setDpmUrl(sprintf('https://dpm.lol/%s', $encodedSummoner));
            $em->persist($registration);
        }

        $em->flush();

        return $this->json([
            'message' => sprintf('Добавлено тестовых игроков: %d', $toCreate),
            'created' => $toCreate,
        ]);
    }

    #[Route('/api/dev/tournaments/{id}/randomize-ranks', name: 'app_dev_randomize_ranks', methods: ['POST'])]
    public function randomizeRanks(
        int $id,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
    ): JsonResponse {
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return $this->json(['error' => 'Доступно только в dev-режиме'], 403);
        }

        if (!$user || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return $this->json(['error' => 'Требуются права администратора'], 403);
        }

        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        $registrations = $em->getRepository(TournamentRegistration::class)->findBy([
            'tournament' => $tournament,
        ]);

        $rankPool = self::RANK_PRESETS['mixed'];
        $updated = 0;

        foreach ($registrations as $reg) {
            $regUser = $reg->getUser();
            if (!$regUser || !str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
                continue;
            }

            $newRank = $rankPool[array_rand($rankPool)];
            $reg->setLolRank($newRank);

            foreach ($regUser->getRiotLeagueAccounts() as $acc) {
                if ($acc->isPrimary()) {
                    $acc->setLolRank($newRank);
                }
            }
            $updated++;
        }

        $em->flush();

        return $this->json([
            'message' => sprintf('Ранги обновлены у %d ботов', $updated),
            'updated' => $updated,
        ]);
    }

    #[Route('/api/dev/tournaments/{id}/clear-bots', name: 'app_dev_clear_bots', methods: ['DELETE'])]
    public function clearBots(
        int $id,
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
    ): JsonResponse {
        if ($this->getParameter('kernel.environment') !== 'dev') {
            return $this->json(['error' => 'Доступно только в dev-режиме'], 403);
        }

        if (!$user || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return $this->json(['error' => 'Требуются права администратора'], 403);
        }

        $tournament = $em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'Турнир не найден'], 404);
        }

        $regRepo = $em->getRepository(TournamentRegistration::class);
        $registrations = $regRepo->findBy(['tournament' => $tournament]);

        $removed = 0;
        foreach ($registrations as $reg) {
            $regUser = $reg->getUser();
            if (!$regUser || !str_starts_with((string) $regUser->getDiscordId(), self::BOT_PREFIX)) {
                continue;
            }

            $em->remove($reg);
            $removed++;

            $otherRegsCount = $regRepo->count(['user' => $regUser]);
            if ($otherRegsCount <= 1) {
                $em->remove($regUser);
            }
        }

        $em->flush();

        return $this->json([
            'message' => sprintf('Удалено тестовых игроков: %d', $removed),
            'removed' => $removed,
        ]);
    }
}
