<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

class DevController extends AbstractController
{
    #[Route('/api/dev/toggle-admin', name: 'app_dev_toggle_admin', methods: ['POST'])]
    public function toggleAdmin(
        #[CurrentUser] ?User $user,
        EntityManagerInterface $em,
        TokenStorageInterface $tokenStorage,
    ): JsonResponse {
        // Защита: эндпоинт работает только в окружении разработки (dev)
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

        // Перевыпускаем токен в сессии для firewall 'main' с актуальными ролями
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $tokenStorage->setToken($token);

        return $this->json([
            'message' => $isAdminNow ? 'Права ROLE_ADMIN выданы' : 'Права ROLE_ADMIN сняты',
            'isAdmin' => $isAdminNow,
            'roles' => $user->getRoles(),
        ]);
    }
}
