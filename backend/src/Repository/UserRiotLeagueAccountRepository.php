<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\UserRiotLeagueAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserRiotLeagueAccount>
 */
class UserRiotLeagueAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserRiotLeagueAccount::class);
    }
}
