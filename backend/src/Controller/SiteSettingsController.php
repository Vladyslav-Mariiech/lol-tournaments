<?php

namespace App\Controller;

use App\Entity\AccountAuditLog;
use App\Entity\SiteSetting;
use App\Entity\User;
use App\Repository\SiteSettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class SiteSettingsController extends AbstractController
{
    private const KEY_HOME_EFFECTS = 'home_effects';
    private const ALLOWED_PALETTES = ['crimson', 'lilac'];
    private const ALLOWED_CURSOR_EFFECTS = ['off', 'sakura', 'pollen', 'wind', 'glow'];

    private const DEFAULT_HOME_EFFECTS = [
        'palette' => 'crimson',
        'showArt' => false,
        'overText' => false,
        'fly' => false,
        'cursorEffect' => 'off',
    ];

    #[Route('/api/site/home-effects', name: 'api_site_home_effects_get', methods: ['GET'])]
    public function getHomeEffects(SiteSettingRepository $repository): JsonResponse
    {
        try {
            $setting = $repository->find(self::KEY_HOME_EFFECTS);
            $value = $setting ? $setting->getValue() : [];
        } catch (\Throwable) {
            $value = [];
        }

        return $this->json($this->normalize($value));
    }

    #[Route('/api/admin/site/home-effects', name: 'api_admin_site_home_effects_update', methods: ['PATCH'])]
    #[IsGranted('ROLE_OWNER')]
    public function updateHomeEffects(
        Request $request,
        SiteSettingRepository $repository,
        EntityManagerInterface $em,
        #[CurrentUser] ?User $currentUser,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json([
                'code' => 'INVALID_JSON_PAYLOAD',
                'error' => 'Invalid JSON request body',
            ], Response::HTTP_BAD_REQUEST);
        }

        $setting = $repository->find(self::KEY_HOME_EFFECTS);
        $current = $this->normalize($setting ? $setting->getValue() : []);

        if (!empty($payload['reset'])) {
            $next = self::DEFAULT_HOME_EFFECTS;
        } else {
            $next = $current;

            if (array_key_exists('palette', $payload)) {
                $palette = (string) $payload['palette'];
                if (!in_array($palette, self::ALLOWED_PALETTES, true)) {
                    return $this->json([
                        'code' => 'INVALID_PALETTE',
                        'error' => 'Invalid palette value',
                    ], Response::HTTP_BAD_REQUEST);
                }
                $next['palette'] = $palette;
            }

            if (array_key_exists('cursorEffect', $payload)) {
                $cursorEffect = (string) $payload['cursorEffect'];
                if (!in_array($cursorEffect, self::ALLOWED_CURSOR_EFFECTS, true)) {
                    return $this->json([
                        'code' => 'INVALID_CURSOR_EFFECT',
                        'error' => 'Invalid cursor effect value',
                    ], Response::HTTP_BAD_REQUEST);
                }
                $next['cursorEffect'] = $cursorEffect;
            }

            foreach (['showArt', 'overText', 'fly'] as $boolField) {
                if (array_key_exists($boolField, $payload)) {
                    $next[$boolField] = (bool) $payload[$boolField];
                }
            }
        }

        if (!$setting) {
            $setting = new SiteSetting(self::KEY_HOME_EFFECTS, $next);
            $em->persist($setting);
        } else {
            $setting->setValue($next);
        }

        if ($currentUser) {
            $log = new AccountAuditLog();
            $log->setUser($currentUser);
            $log->setAction('SITE_HOME_EFFECTS_UPDATE');
            $log->setDetails($next);
            $em->persist($log);
        }

        $em->flush();

        return $this->json($next);
    }

    private function normalize(array $raw): array
    {
        $palette = is_string($raw['palette'] ?? null) && in_array($raw['palette'], self::ALLOWED_PALETTES, true)
            ? $raw['palette']
            : self::DEFAULT_HOME_EFFECTS['palette'];

        $cursorEffect = is_string($raw['cursorEffect'] ?? null) && in_array($raw['cursorEffect'], self::ALLOWED_CURSOR_EFFECTS, true)
            ? $raw['cursorEffect']
            : self::DEFAULT_HOME_EFFECTS['cursorEffect'];

        return [
            'palette' => $palette,
            'showArt' => array_key_exists('showArt', $raw) ? (bool) $raw['showArt'] : self::DEFAULT_HOME_EFFECTS['showArt'],
            'overText' => array_key_exists('overText', $raw) ? (bool) $raw['overText'] : self::DEFAULT_HOME_EFFECTS['overText'],
            'fly' => array_key_exists('fly', $raw) ? (bool) $raw['fly'] : self::DEFAULT_HOME_EFFECTS['fly'],
            'cursorEffect' => $cursorEffect,
        ];
    }
}
