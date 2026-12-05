<?php

declare(strict_types=1);

namespace App\Service\Tournament;

use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Repository\TournamentRegistrationRepository;
use App\Service\RiotApiService;
use Doctrine\ORM\EntityManagerInterface;

final class RegistrationSyncService
{
    public function __construct(
        private readonly TournamentRegistrationRepository $registrationRepository,
        private readonly RiotApiService $riotApiService,
        private readonly EntityManagerInterface $em,
    ) {}

    public function syncUserOpenRegistrations(User $user): void
    {
        $primary = $user->getPrimaryRiotLeagueAccount();
        if (!$primary) {
            return;
        }

        $registrations = $this->registrationRepository->findBy(['user' => $user]);
        if ($registrations === []) {
            return;
        }

        $secondary = $user->getSecondaryRiotLeagueAccountsData();
        $links = $this->riotApiService->buildExternalLinks($primary->getRiotId(), $primary->getRegion() ?? 'euw1');

        foreach ($registrations as $reg) {
            if ($reg->getTournament()?->getStatus() !== 'registration') {
                continue;
            }

            $reg->setRiotId($primary->getRiotId());
            $reg->setRegion($primary->getRegion());
            $reg->setLolRank($primary->getLolRank());
            $reg->setSecondaryAccounts($secondary);
            $reg->setOpggUrl($links['opgg']);
            $reg->setLeagueofgraphsUrl($links['leagueOfGraphs']);
            $reg->setDpmUrl($links['dpm']);
        }

        $this->em->flush();
    }
}
