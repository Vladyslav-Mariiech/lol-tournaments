<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Tournament;
use App\Entity\TournamentMatch;
use App\Entity\User;
use App\Security\Voter\TournamentVoter;
use App\Service\Bracket\BracketGeneratorService;
use App\Entity\ChampionDraftSession;
use App\Service\Bracket\BracketStateBuilder;
use App\Service\Drafter\ChampionDrafterService;
use App\Service\TournamentEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class BracketController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BracketGeneratorService $generatorService,
        private readonly BracketStateBuilder $stateBuilder,
        private readonly ChampionDrafterService $drafterService,
        private readonly TournamentEventPublisher $eventPublisher,
    ) {}

    #[Route('/api/tournaments/{id}/bracket', name: 'app_tournament_bracket_state', methods: ['GET'])]
    public function getState(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        $canManage = $user !== null && $this->isGranted(TournamentVoter::MANAGE, $tournament);
        $state = $this->stateBuilder->build($tournament, $user, $canManage);
        $state['canManage'] = $canManage;

        return $this->json($state);
    }

    #[Route('/api/tournaments/{id}/bracket/seeding', name: 'app_tournament_bracket_seeding', methods: ['POST'])]
    public function updateSeeding(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $format = (string) ($payload['format'] ?? 'single_elimination');
        $thirdPlaceMatch = (bool) ($payload['thirdPlaceMatch'] ?? false);
        $seedingMode = (string) ($payload['seedingMode'] ?? 'roster_strength');
        $teamIds = isset($payload['teamIds']) && is_array($payload['teamIds'])
            ? array_values(array_map('intval', $payload['teamIds']))
            : [];

        try {
            $this->generatorService->updateSeedingConfig(
                $tournament,
                $format,
                $thirdPlaceMatch,
                $seedingMode,
                $teamIds,
            );
            $state = $this->stateBuilder->build($tournament, null, true);
            $this->publishBracketUpdate($id, 'bracket_seeding_updated');
            return $this->json($state);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/bracket/generate', name: 'app_tournament_bracket_generate', methods: ['POST'])]
    public function generate(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $defaultBestOf = (int) ($payload['defaultBestOf'] ?? 1);
        $finalBestOf = isset($payload['finalBestOf']) ? (int) $payload['finalBestOf'] : null;

        try {
            if (isset($payload['format']) || isset($payload['seedingMode']) || isset($payload['teamIds'])) {
                $this->generatorService->updateSeedingConfig(
                    $tournament,
                    (string) ($payload['format'] ?? 'single_elimination'),
                    (bool) ($payload['thirdPlaceMatch'] ?? false),
                    (string) ($payload['seedingMode'] ?? 'manual'),
                    isset($payload['teamIds']) && is_array($payload['teamIds'])
                        ? array_values(array_map('intval', $payload['teamIds']))
                        : [],
                );
            }

            $this->generatorService->generateBracket($tournament, $defaultBestOf, $finalBestOf);
            $state = $this->stateBuilder->build($tournament, null, true);
            $this->publishBracketUpdate($id, 'bracket_generated');
            return $this->json($state);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/bracket/matches/{matchId}/report', name: 'app_tournament_bracket_report', methods: ['POST'])]
    public function reportMatch(
        int $id,
        int $matchId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $match = $this->em->getRepository(TournamentMatch::class)->find($matchId);
        if (!$match || $match->getTournament()?->getId() !== $tournament->getId()) {
            return $this->json(['error' => 'MATCH_NOT_FOUND'], 404);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $scoreA = (int) ($payload['scoreA'] ?? 0);
        $scoreB = (int) ($payload['scoreB'] ?? 0);
        $bestOf = isset($payload['bestOf']) ? (int) $payload['bestOf'] : null;

        try {
            $this->generatorService->reportMatchScore($match, $scoreA, $scoreB, $bestOf);
            if ($this->em->getRepository(ChampionDraftSession::class)->findOneBy(['tournamentMatch' => $match]) !== null) {
                $this->drafterService->getOrCreateForMatch($match);
            }
            $state = $this->stateBuilder->build($tournament, null, true);
            $this->publishBracketUpdate($id, 'bracket_match_reported');
            return $this->json($state);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/bracket/matches/{matchId}', name: 'app_tournament_bracket_match_config', methods: ['PATCH'])]
    public function updateMatch(
        int $id,
        int $matchId,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        $match = $this->em->getRepository(TournamentMatch::class)->find($matchId);
        if (!$match || $match->getTournament()?->getId() !== $tournament->getId()) {
            return $this->json(['error' => 'MATCH_NOT_FOUND'], 404);
        }

        $payload = json_decode($request->getContent(), true) ?? [];
        $bestOf = (int) ($payload['bestOf'] ?? 1);
        $applyToRound = (bool) ($payload['applyToRound'] ?? false);

        try {
            $this->generatorService->updateMatchBestOf($match, $bestOf, $applyToRound);
            $affectedMatches = $applyToRound
                ? $this->em->getRepository(TournamentMatch::class)->findBy([
                    'bracket' => $match->getBracket(),
                    'stage' => $match->getStage(),
                    'roundNumber' => $match->getRoundNumber(),
                ])
                : [$match];
            foreach ($affectedMatches as $am) {
                if ($this->em->getRepository(ChampionDraftSession::class)->findOneBy(['tournamentMatch' => $am]) !== null) {
                    $this->drafterService->getOrCreateForMatch($am);
                }
            }
            $state = $this->stateBuilder->build($tournament, null, true);
            $this->publishBracketUpdate($id, 'bracket_match_updated');
            return $this->json($state);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/api/tournaments/{id}/bracket/reset', name: 'app_tournament_bracket_reset', methods: ['POST'])]
    public function reset(
        int $id,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        $tournament = $this->em->getRepository(Tournament::class)->find($id);
        if (!$tournament) {
            return $this->json(['error' => 'TOURNAMENT_NOT_FOUND'], 404);
        }

        if (!$this->isGranted(TournamentVoter::MANAGE, $tournament)) {
            return $this->json(['error' => 'FORBIDDEN'], 403);
        }

        try {
            $this->generatorService->resetBracketToSeeding($tournament);
            $state = $this->stateBuilder->build($tournament, null, true);
            $this->publishBracketUpdate($id, 'bracket_reset');
            return $this->json($state);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }


    private function publishBracketUpdate(int $tournamentId, string $type): void
    {
        $this->eventPublisher->publish(
            [
                '/tournaments/events',
                sprintf('/tournaments/%d', $tournamentId),
                sprintf('/tournaments/%d/bracket', $tournamentId),
            ],
            [
                'type' => $type,
                'tournamentId' => $tournamentId,
            ],
        );
    }
}
