<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Service\Achievement\AchievementService;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/players')]
final class PlayerProfileController extends AbstractController
{
    #[Route('/{id<\d+>}', name: 'api_player_public_profile', methods: ['GET'])]
    public function getPublicProfile(
        int $id,
        RankTierResolver $rankResolver,
        AchievementService $achievementService,
        EntityManagerInterface $em,
    ): JsonResponse {
        $user = $em->getRepository(User::class)->find($id);
        if (!$user || str_starts_with($user->getDiscordId() ?? '', 'dev_bot_')) {
            return $this->json(['error' => 'Профиль игрока не найден'], Response::HTTP_NOT_FOUND);
        }

        $accounts = [];
        foreach ($user->getRiotLeagueAccounts() as $acc) {
            if ($acc->isUnlinked()) {
                continue;
            }
            $rawStats = $acc->getStatsJson();
            if (is_array($rawStats)) {
                unset($rawStats['cachedMatches']);
            }
            $accounts[] = [
                'id' => $acc->getId(),
                'riotId' => $acc->getRiotId(),
                'gameName' => $acc->getGameName(),
                'tagLine' => $acc->getTagLine(),
                'region' => $acc->getRegion(),
                'lolRank' => $acc->getLolRank(),
                'tierSlug' => $rankResolver->getTierSlug($acc->getLolRank()),
                'isPrimary' => $acc->isPrimary(),
                'statsJson' => $rawStats,
                'statsUpdatedAt' => $acc->getStatsUpdatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        usort($accounts, static fn (array $a, array $b): int => ($b['isPrimary'] <=> $a['isPrimary']) ?: ($a['id'] <=> $b['id']));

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
                'username' => $user->getUsername(),
            'discordUsername' => $user->getDiscordUsername() ?? $user->getUsername(),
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
            'registrations' => $serializedRegistrations,
        ]);
    }
}
