<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Exception\ApiException;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Repository\UserRiotLeagueAccountRepository;
use App\Service\RiotApiService;
use App\Service\Tournament\RegistrationSyncService;
use App\Service\TournamentRegistrationService;
use App\Service\UserAccountService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[TestDox('Мягкая привязка Riot ID и лёгкие твинки (TournamentRegistrationService / UserAccountService)')]
final class TournamentRegistrationSoftLinkTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    #[TestDox('Мягкая привязка разрешает один Riot ID разным игрокам, но блокирует дубль у одного пользователя')]
    public function testSoftLinkingAllowsSameRiotIdAcrossDifferentUsersButBlocksDuplicateOnSameUser(): void
    {
        $riotApi = $this->createStub(RiotApiService::class);
        $riotApi->method('getPlayerData')->willReturn([
            'puuid' => 'puuid-shared-main-123',
            'gameName' => 'SharedMain',
            'tagLine' => 'EUW',
            'foundRegion' => 'euw1',
            'rankDisplay' => 'Diamond II (50 LP)',
        ]);

        $storedAccounts = [];
        $accountRepo = $this->createStub(UserRiotLeagueAccountRepository::class);
        $accountRepo->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use (&$storedAccounts): ?UserRiotLeagueAccount {
                foreach ($storedAccounts as $acc) {
                    if (($criteria['isUnlinked'] ?? false) !== $acc->isUnlinked()) {
                        continue;
                    }
                    if (isset($criteria['puuid']) && $acc->getPuuid() !== $criteria['puuid']) {
                        continue;
                    }
                    if (isset($criteria['user']) && $acc->getUser() !== $criteria['user']) {
                        continue;
                    }
                    return $acc;
                }
                return null;
            }
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(
            static function (object $entity) use (&$storedAccounts): void {
                if ($entity instanceof UserRiotLeagueAccount) {
                    $storedAccounts[] = $entity;
                }
            }
        );

        $regRepo = $this->createStub(TournamentRegistrationRepository::class);
        $regRepo->method('findBy')->willReturn([]);
        $syncService = new RegistrationSyncService($regRepo, $riotApi, $em);

        $service = new UserAccountService($riotApi, $accountRepo, $syncService, $em);

        $userA = new User();
        $userA->setUsername('PlayerOne');
        $userA->setDiscordId('100001');
        $this->setEntityId($userA, 1);

        $userB = new User();
        $userB->setUsername('PlayerTwo');
        $userB->setDiscordId('100002');
        $this->setEntityId($userB, 2);

        $accA = $service->linkAccount($userA, 'SharedMain#EUW', 'euw1', true);
        self::assertSame('SharedMain#EUW', $accA->getRiotId());
        self::assertTrue($accA->isPrimary());

        $accB = $service->linkAccount($userB, 'SharedMain#EUW', 'euw1', true);
        self::assertSame('SharedMain#EUW', $accB->getRiotId());
        self::assertTrue($accB->isPrimary());

        $this->expectException(BadRequestHttpException::class);
        $service->linkAccount($userB, 'SharedMain#EUW', 'euw1', false);
    }

    #[TestDox('Лёгкие твинки не сохраняются в профиль и корректно обрабатывают отсутствие данных Riot API')]
    public function testLightweightAltAccountsSkipProfilePersistenceAndHandleMissingRiotData(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE Test Cup');
        $tournament->setStatus('registration');
        $this->setEntityId($tournament, 10);

        $user = new User();
        $user->setUsername('MainCaptain');
        $user->setDiscordId('200001');
        $this->setEntityId($user, 10);

        $primaryAcc = new UserRiotLeagueAccount();
        $primaryAcc->setUser($user);
        $primaryAcc->setPuuid('puuid-main-10');
        $primaryAcc->setGameName('MainPlayer');
        $primaryAcc->setTagLine('EUW');
        $primaryAcc->setRegion('euw1');
        $primaryAcc->setLolRank('Master (130 LP)');
        $primaryAcc->setIsPrimary(true);
        $this->setEntityId($primaryAcc, 101);
        $user->addRiotLeagueAccount($primaryAcc);

        $unselectedLinkedAlt = new UserRiotLeagueAccount();
        $unselectedLinkedAlt->setUser($user);
        $unselectedLinkedAlt->setPuuid('puuid-alt-unselected');
        $unselectedLinkedAlt->setGameName('UnselectedAlt');
        $unselectedLinkedAlt->setTagLine('RU1');
        $unselectedLinkedAlt->setRegion('ru');
        $unselectedLinkedAlt->setLolRank('Diamond I (78 LP)');
        $unselectedLinkedAlt->setIsPrimary(false);
        $this->setEntityId($unselectedLinkedAlt, 102);
        $user->addRiotLeagueAccount($unselectedLinkedAlt);

        $tournamentRepo = $this->createStub(TournamentRepository::class);
        $tournamentRepo->method('find')->willReturn($tournament);

        $regRepo = $this->createStub(TournamentRegistrationRepository::class);
        $regRepo->method('findOneBy')->willReturn(null);
        $regRepo->method('findBy')->willReturn([]);

        $accountService = $this->createMock(UserAccountService::class);
        $accountService->expects(self::never())->method('linkAccount');

        $riotApi = $this->createStub(RiotApiService::class);
        $riotApi->method('getPlayerData')->willReturnCallback(
            static function (string $riotId): ?array {
                if (mb_strtolower($riotId) === 'cookiemonster#rofl') {
                    return [
                        'puuid' => 'puuid-cookie',
                        'gameName' => 'CookieMonster',
                        'tagLine' => 'ROFL',
                        'foundRegion' => 'ru',
                        'rankDisplay' => 'Gold II (40 LP)',
                    ];
                }
                return null;
            }
        );
        $riotApi->method('buildExternalLinks')->willReturn([
            'opgg' => 'https://op.gg/test',
            'leagueOfGraphs' => 'https://leagueofgraphs.com/test',
            'dpm' => 'https://dpm.lol/test',
        ]);

        $persistedReg = null;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(
            static function (object $entity) use (&$persistedReg): void {
                if ($entity instanceof TournamentRegistration) {
                    $persistedReg = $entity;
                }
            }
        );

        $service = new TournamentRegistrationService(
            $tournamentRepo,
            $regRepo,
            $accountService,
            $riotApi,
            $em,
            new NullLogger(),
        );

        $result = $service->registerUser($user, 10, [
            'accounts' => [
                ['accountId' => 101, 'isCaptainWilling' => true],
                ['riotId' => 'CookieMonster#ROFL', 'region' => 'ru'],
                ['riotId' => 'OfflineSmurf#EUW', 'region' => 'euw1'],
                ['riotId' => 'cookiemonster#rofl', 'region' => 'ru'],
                ['riotId' => 'mainplayer#euw', 'region' => 'euw1'],
            ],
        ]);

        self::assertCount(1, $result);
        self::assertInstanceOf(TournamentRegistration::class, $persistedReg);
        self::assertTrue($persistedReg->isCaptainWilling());

        $alts = $persistedReg->getSecondaryAccounts();
        self::assertCount(2, $alts);
        self::assertSame('CookieMonster#ROFL', $alts[0]['riotId']);
        self::assertSame('Gold II (40 LP)', $alts[0]['lolRank']);
        self::assertSame('OfflineSmurf#EUW', $alts[1]['riotId']);
        self::assertSame('Unranked', $alts[1]['lolRank']);
    }

    #[TestDox('Повторная регистрация основного Riot ID в одном турнире блокируется')]
    public function testDuplicatePrimaryRiotIdInSameTournamentIsBlocked(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE Cup 2');
        $tournament->setStatus('registration');
        $this->setEntityId($tournament, 20);

        $existingReg = new TournamentRegistration();
        $existingReg->setTournament($tournament);
        $existingReg->setRiotId('TakenMain#EUW');

        $user = new User();
        $user->setUsername('Spoofer');
        $user->setDiscordId('300001');
        $this->setEntityId($user, 30);

        $acc = new UserRiotLeagueAccount();
        $acc->setUser($user);
        $acc->setPuuid('puuid-taken');
        $acc->setGameName('takenmain');
        $acc->setTagLine('euw');
        $acc->setRegion('euw1');
        $acc->setIsPrimary(true);
        $this->setEntityId($acc, 301);
        $user->addRiotLeagueAccount($acc);

        $tournamentRepo = $this->createStub(TournamentRepository::class);
        $tournamentRepo->method('find')->willReturn($tournament);

        $regRepo = $this->createStub(TournamentRegistrationRepository::class);
        $regRepo->method('findOneBy')->willReturn(null);
        $regRepo->method('findBy')->willReturn([$existingReg]);

        $service = new TournamentRegistrationService(
            $tournamentRepo,
            $regRepo,
            $this->createStub(UserAccountService::class),
            $this->createStub(RiotApiService::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
        );

        try {
            $service->registerUser($user, 20, [
                'accounts' => [
                    ['accountId' => 301, 'isCaptainWilling' => false],
                ],
            ]);
            self::fail('Expected ApiException RIOT_ID_ALREADY_IN_TOURNAMENT');
        } catch (ApiException $e) {
            self::assertSame('RIOT_ID_ALREADY_IN_TOURNAMENT', $e->getErrorCode());
        }
    }

    #[TestDox('Принудительная отвязка админом снимает аккаунт у нарушителя и повышает запасной')]
    public function testForceUnlinkByAdminUnlinksTargetAndPromotesBackupAccount(): void
    {
        $offender = new User();
        $offender->setUsername('OffenderUser');
        $offender->setDiscordId('400001');
        $this->setEntityId($offender, 40);

        $admin = new User();
        $admin->setUsername('Moderator');
        $admin->setDiscordId('900001');
        $this->setEntityId($admin, 90);

        $stolenAcc = new UserRiotLeagueAccount();
        $stolenAcc->setUser($offender);
        $stolenAcc->setPuuid('puuid-stolen');
        $stolenAcc->setGameName('VictimMain');
        $stolenAcc->setTagLine('EUW');
        $stolenAcc->setRegion('euw1');
        $stolenAcc->setIsPrimary(true);
        $this->setEntityId($stolenAcc, 401);
        $offender->addRiotLeagueAccount($stolenAcc);

        $backupAcc = new UserRiotLeagueAccount();
        $backupAcc->setUser($offender);
        $backupAcc->setPuuid('puuid-backup');
        $backupAcc->setGameName('OffenderReal');
        $backupAcc->setTagLine('RU1');
        $backupAcc->setRegion('ru');
        $backupAcc->setLolRank('Platinum IV (12 LP)');
        $backupAcc->setIsPrimary(false);
        $this->setEntityId($backupAcc, 402);
        $offender->addRiotLeagueAccount($backupAcc);

        $openTournament = new Tournament();
        $openTournament->setStatus('registration');

        $openReg = new TournamentRegistration();
        $openReg->setTournament($openTournament);
        $openReg->setUser($offender);
        $openReg->setRiotId('VictimMain#EUW');

        $regRepo = $this->createMock(TournamentRegistrationRepository::class);
        $regRepo->expects(self::once())
            ->method('findBy')
            ->with(['user' => $offender])
            ->willReturn([$openReg]);

        $riotApi = $this->createStub(RiotApiService::class);
        $riotApi->method('buildExternalLinks')->willReturn([
            'opgg' => 'https://op.gg/backup',
            'leagueOfGraphs' => 'https://leagueofgraphs.com/backup',
            'dpm' => 'https://dpm.lol/backup',
        ]);

        $em = $this->createStub(EntityManagerInterface::class);
        $syncService = new RegistrationSyncService($regRepo, $riotApi, $em);

        $service = new UserAccountService(
            $riotApi,
            $this->createStub(UserRiotLeagueAccountRepository::class),
            $syncService,
            $em,
        );

        $service->forceUnlinkByAdmin($stolenAcc, $admin, 10);

        self::assertTrue($stolenAcc->isUnlinked());
        self::assertFalse($stolenAcc->isPrimary());
        self::assertTrue($backupAcc->isPrimary());
        self::assertSame('OffenderReal#RU1', $openReg->getRiotId());
    }
}
