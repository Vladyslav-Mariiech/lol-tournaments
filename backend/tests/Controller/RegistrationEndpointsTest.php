<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\RegistrationAdminController;
use App\Controller\TournamentController;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserRiotLeagueAccount;
use App\Exception\ApiException;
use App\Repository\TournamentRegistrationRepository;
use App\Repository\TournamentRepository;
use App\Service\League\RankTierResolver;
use App\Service\TournamentEventPublisher;
use App\Service\TournamentRegistrationService;
use App\Service\UserAccountService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[TestDox('HTTP-контракты регистрации и модерации конфликтов (Controllers)')]
final class RegistrationEndpointsTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function createControllerContainer(bool $isGranted = true): ContainerInterface
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn($isGranted);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'security.authorization_checker'
        );
        $container->method('get')->willReturnCallback(
            static fn (string $id): mixed => $id === 'security.authorization_checker' ? $authChecker : null
        );

        return $container;
    }

    #[TestDox('POST /register требует авторизации (401 AUTH_REQUIRED)')]
    public function testRegisterRequiresAuthentication(): void
    {
        $controller = new TournamentController();
        $controller->setContainer($this->createControllerContainer());

        $regService = $this->createMock(TournamentRegistrationService::class);
        $regService->expects(self::never())->method('registerUser');

        $publisher = new TournamentEventPublisher($this->createStub(HubInterface::class));
        $response = $controller->register(10, new Request([], [], [], [], [], [], '{}'), $regService, $publisher, null);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame('AUTH_REQUIRED', $data['code']);
    }

    #[TestDox('POST /register регистрирует аккаунты (201 Created) и публикует событие в Mercure')]
    public function testRegisterReturnsCreatedAndPublishesMercureEvent(): void
    {
        $controller = new TournamentController();
        $controller->setContainer($this->createControllerContainer());

        $user = new User();
        $user->setUsername('Rayden');
        $user->setDiscordId('123456');
        $this->setEntityId($user, 1);

        $regService = $this->createMock(TournamentRegistrationService::class);
        $regService->expects(self::once())
            ->method('registerUser')
            ->willReturn([new TournamentRegistration()]);

        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())
            ->method('publish')
            ->willReturn('urn:uuid:reg-created');

        $publisher = new TournamentEventPublisher($hub);
        $request = new Request([], [], [], [], [], [], json_encode([
            'accounts' => [
                ['accountId' => 1, 'isCaptainWilling' => true],
                ['riotId' => 'CookieMonster#ROFL', 'region' => 'ru'],
            ],
        ], JSON_THROW_ON_ERROR));

        $response = $controller->register(15, $request, $regService, $publisher, $user);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame(1, $data['totalRegistered']);
    }

    #[TestDox('POST /register возвращает структурированную ошибку ApiException (code, error, params)')]
    public function testRegisterPropagatesApiExceptionPayload(): void
    {
        $controller = new TournamentController();
        $controller->setContainer($this->createControllerContainer());

        $user = new User();
        $user->setUsername('PlayerTwo');
        $user->setDiscordId('654321');

        $regService = $this->createStub(TournamentRegistrationService::class);
        $regService->method('registerUser')->willThrowException(
            new ApiException(
                'RIOT_ID_ALREADY_IN_TOURNAMENT',
                'Riot ID Taken#EUW is already registered in this tournament',
                Response::HTTP_BAD_REQUEST,
                ['riotId' => 'Taken#EUW'],
            )
        );

        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');

        $publisher = new TournamentEventPublisher($hub);
        $response = $controller->register(15, new Request([], [], [], [], [], [], '{}'), $regService, $publisher, $user);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame('RIOT_ID_ALREADY_IN_TOURNAMENT', $data['code']);
        self::assertSame('Taken#EUW', $data['params']['riotId']);
    }

    #[TestDox('Админская отвязка конфликта удаляет заявку нарушителя и отправляет событие в Mercure')]
    public function testAdminUnlinkConflictAccountRemovesOffenderEntryAndPublishesEvent(): void
    {
        $controller = new RegistrationAdminController();
        $controller->setContainer($this->createControllerContainer(true));

        $organizer = new User();
        $organizer->setUsername('OrgAdmin');
        $organizer->setDiscordId('999001');
        $this->setEntityId($organizer, 99);

        $tournament = new Tournament();
        $tournament->setName('ACE Cup');
        $this->setEntityId($tournament, 5);

        $offenderAccount = new UserRiotLeagueAccount();
        $offenderAccount->setGameName('StolenMain');
        $offenderAccount->setTagLine('EUW');
        $this->setEntityId($offenderAccount, 77);

        $offenderReg = new TournamentRegistration();
        $offenderReg->setTournament($tournament);
        $offenderReg->setRiotId('StolenMain#EUW');
        $this->setEntityId($offenderReg, 88);

        $tournamentRepo = $this->createStub(EntityRepository::class);
        $tournamentRepo->method('find')->willReturn($tournament);

        $accountRepo = $this->createStub(EntityRepository::class);
        $accountRepo->method('find')->willReturn($offenderAccount);

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('findBy')->willReturn([$offenderReg]);
        $regRepo->method('find')->willReturn($offenderReg);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                Tournament::class => $tournamentRepo,
                UserRiotLeagueAccount::class => $accountRepo,
                TournamentRegistration::class => $regRepo,
                default => throw new \InvalidArgumentException($class),
            }
        );
        $em->expects(self::once())->method('remove')->with($offenderReg);
        $em->expects(self::once())->method('flush');

        $accountService = $this->createMock(UserAccountService::class);
        $accountService->expects(self::once())
            ->method('forceUnlinkByAdmin')
            ->with($offenderAccount, $organizer, 5);

        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())
            ->method('publish')
            ->willReturn('urn:uuid:conflict-resolved');

        $request = new Request([], [], [], [], [], [], json_encode([
            'accountId' => 77,
            'removeRegistrationId' => 88,
        ], JSON_THROW_ON_ERROR));

        $response = $controller->unlinkConflictAccount(
            5,
            $request,
            $organizer,
            $em,
            $accountService,
            new TournamentEventPublisher($hub),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertTrue($data['unlinked']);
    }

    #[TestDox('Админская отвязка конфликта отклоняет пользователя без прав управления турниром (403)')]
    public function testAdminUnlinkConflictAccountRejectsUnauthorizedUser(): void
    {
        $controller = new RegistrationAdminController();
        $controller->setContainer($this->createControllerContainer(false));

        $regularUser = new User();
        $regularUser->setUsername('RandomPlayer');
        $regularUser->setDiscordId('111222');

        $tournament = new Tournament();
        $this->setEntityId($tournament, 5);

        $tournamentRepo = $this->createStub(EntityRepository::class);
        $tournamentRepo->method('find')->willReturn($tournament);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($tournamentRepo);

        $accountService = $this->createMock(UserAccountService::class);
        $accountService->expects(self::never())->method('forceUnlinkByAdmin');

        $response = $controller->unlinkConflictAccount(
            5,
            new Request([], [], [], [], [], [], '{"accountId":77}'),
            $regularUser,
            $em,
            $accountService,
            new TournamentEventPublisher($this->createStub(HubInterface::class)),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    #[TestDox('GET /registrations возвращает список участников без cachedMatches и не падает с ошибкой EntityManager')]
    public function testGetRegistrationsReturnsParticipantsWithoutCachedMatches(): void
    {
        $controller = new TournamentController();
        $controller->setContainer($this->createControllerContainer(true));

        $tournament = new Tournament();
        $tournament->setName('ACE CUP 1');
        $tournament->setStatus('registration');
        $tournament->setDraftMode('budget');
        $tournament->setTeamBudget(30);
        $this->setEntityId($tournament, 10);

        $user = new User();
        $user->setUsername('SeniorVibecoder');
        $user->setDiscordId('259760117040283648');
        $this->setEntityId($user, 1);

        $account = new UserRiotLeagueAccount();
        $account->setPuuid('test-puuid-123');
        $account->setGameName('SeniorVibecoder');
        $account->setTagLine('php');
        $account->setRegion('euw1');
        $account->setLolRank('Master (130 LP)');
        $account->setIsPrimary(true);
        $account->setIsUnlinked(false);
        $account->setStatsJson([
            'solo' => ['tier' => 'Master', 'division' => 'I', 'lp' => 130],
            'mainRoles' => ['TOP'],
            'cachedMatches' => [
                'EUW1_8049950179' => ['k' => 2, 'd' => 4, 'a' => 2, 'pos' => 'TOP'],
            ],
        ]);
        $this->setEntityId($account, 5);
        $user->addRiotLeagueAccount($account);

        $reg = new TournamentRegistration();
        $reg->setTournament($tournament);
        $reg->setUser($user);
        $reg->setRiotId('SeniorVibecoder#php');
        $reg->setLolRank('Master (130 LP)');
        $reg->setCheckinStatus('pending');
        $this->setEntityId($reg, 219);

        $tournamentRepo = $this->createStub(TournamentRepository::class);
        $tournamentRepo->method('find')->willReturn($tournament);

        $registrationRepo = $this->createStub(TournamentRegistrationRepository::class);
        $registrationRepo->method('findBy')->willReturn([$reg]);

        $accountRepo = $this->createMock(EntityRepository::class);
        $accountRepo->expects(self::once())
            ->method('findBy')
            ->with(['isUnlinked' => false])
            ->willReturn([$account]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())
            ->method('getRepository')
            ->with(UserRiotLeagueAccount::class)
            ->willReturn($accountRepo);

        $response = $controller->getRegistrations(
            10,
            $tournamentRepo,
            $registrationRepo,
            new RankTierResolver(),
            $em,
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $data['totalRegistrations']);
        self::assertTrue($data['tournament']['canManage']);
        self::assertSame([
            'total' => 1,
            'confirmed' => 0,
            'pending' => 1,
            'standby' => 0,
        ], $data['tournament']['checkinStats']);

        $item = $data['registrations'][0];
        self::assertSame(219, $item['id']);
        self::assertSame('SeniorVibecoder#php', $item['riotId']);
        self::assertSame(9, $item['cost']);
        self::assertSame([], $item['accountConflicts']);
        self::assertSame(['TOP'], $item['stats']['mainRoles']);
        self::assertArrayNotHasKey('cachedMatches', $item['stats']);
    }
}
