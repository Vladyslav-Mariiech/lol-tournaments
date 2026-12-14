<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class AuthController extends AbstractController
{
    #[Route('/api/auth/me', name: 'app_auth_me', methods: ['GET'])]
    public function me(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json([
                'authenticated' => false,
            ], 401);
        }

        return $this->json([
            'authenticated' => true,
            'isDev' => $this->getParameter('kernel.environment') === 'dev',
            'permissions' => [
                'canCreateTournament' => $this->isGranted('ROLE_ORGANIZER'),
                'canManageUsers' => $this->isGranted('ROLE_ADMIN'),
                'isAdmin' => $this->isGranted('ROLE_ADMIN'),
                'isOwner' => $this->isGranted('ROLE_OWNER'),
            ],
            'user' => [
                'id' => $user->getId(),
                'discordId' => $user->getDiscordId(),
            'discordUsername' => $user->getDiscordUsername() ?? $user->getUsername(),
                'username' => $user->getUsername(),
                'avatar' => $user->getAvatar(),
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
        ]);
    }

    #[Route('/api/auth/logout', name: 'app_auth_logout', methods: ['GET', 'POST'])]
    public function logout(): void
    {
        throw new \LogicException('Этот метод перехватывается ключом logout в security.yaml');
    }
}
