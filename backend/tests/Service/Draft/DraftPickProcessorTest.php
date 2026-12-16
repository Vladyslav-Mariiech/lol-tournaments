<?php

declare(strict_types=1);

namespace App\Tests\Service\Draft;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Service\Draft\DraftPickProcessor;
use App\Service\Draft\DraftRoleResolver;
use App\Service\Draft\DraftStateBuilder;
use App\Service\League\RankTierResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[TestDox('Логика драфта и перестановка ролей в команде (DraftPickProcessor / DraftRoleResolver)')]
final class DraftPickProcessorTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function makeRegistration(Tournament $tournament, int $id, string $riotId, string $rank): TournamentRegistration
    {
        $reg = new TournamentRegistration();
        $reg->setTournament($tournament);
        $reg->setRiotId($riotId);
        $reg->setLolRank($rank);
        $reg->setCheckinStatus('confirmed');
        $this->setEntityId($reg, $id);

        return $reg;
    }

    private function makeStateBuilder(EntityManagerInterface $em, DraftRoleResolver $roleResolver): DraftStateBuilder
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn('15.24.1');

        return new DraftStateBuilder(
            $em,
            new RankTierResolver(),
            $roleResolver,
            $cache,
            $this->createStub(HttpClientInterface::class),
        );
    }

    #[TestDox('Нормализация сокращений ролей (jg, mid, adc, sup)')]
    public function testRoleResolverNormalizesCommonAliases(): void
    {
        $resolver = new DraftRoleResolver();

        self::assertSame('top', $resolver->normalizeRole('TOP'));
        self::assertSame('jungle', $resolver->normalizeRole('jg'));
        self::assertSame('middle', $resolver->normalizeRole('  Mid '));
        self::assertSame('bottom', $resolver->normalizeRole('ADC'));
        self::assertSame('utility', $resolver->normalizeRole('sup'));
        self::assertNull($resolver->normalizeRole('fill'));
        self::assertNull($resolver->normalizeRole(null));
    }

    #[TestDox('Бюджетный драфт блокирует пик дорогого игрока при нехватке резерва на слоты и завершает драфт на последнем пике')]
    public function testMakePickEnforcesBudgetReserveAndCompletesDraftOnFinalSlot(): void
    {
        $tournament = new Tournament();
        $tournament->setName('Nexus Budget Cup');
        $tournament->setStatus('draft');
        $tournament->setDraftMode('budget');
        $tournament->setTeamBudget(20);
        $this->setEntityId($tournament, 1);

        $captainReg = $this->makeRegistration($tournament, 100, 'Captain#EUW', 'Platinum I (50 LP)');
        $alreadyPickedReg = $this->makeRegistration($tournament, 101, 'Mate#EUW', 'Gold I (10 LP)');

        // Дорогой игрок (Challenger = 10 очков) и два бюджетных (Bronze = 2 очка)
        $expensiveReg = $this->makeRegistration($tournament, 201, 'StarPlayer#EUW', 'Challenger (800 LP)');
        $cheapReg1 = $this->makeRegistration($tournament, 202, 'SolidJungler#EUW', 'Bronze I (40 LP)');
        $cheapReg2 = $this->makeRegistration($tournament, 203, 'SolidSupport#EUW', 'Bronze II (20 LP)');
        $cheapReg3 = $this->makeRegistration($tournament, 204, 'SolidTop#EUW', 'Bronze III (10 LP)');

        $team = new DraftTeam();
        $team->setTournament($tournament);
        $team->setName('Team Alpha');
        $team->setSeedOrder(1);
        $team->setCaptain($captainReg);
        $team->setCaptainRole('top');
        $team->setCaptainCost(6);
        $this->setEntityId($team, 10);

        // Уже потрачено 6 (капитан) + 3 (первый пик) = 9 из 20; остаток 11 на 3 открытых слота
        $filledPick = new DraftPick();
        $filledPick->setTeam($team);
        $filledPick->setPickNumber(1);
        $filledPick->setRoundNumber(1);
        $filledPick->setRegistration($alreadyPickedReg);
        $filledPick->setCost(3);
        $filledPick->setAssignedRole('middle');
        $this->setEntityId($filledPick, 50);

        $currentPick = new DraftPick();
        $currentPick->setTeam($team);
        $currentPick->setPickNumber(2);
        $currentPick->setRoundNumber(2);
        $this->setEntityId($currentPick, 51);

        $allRegistrations = [$captainReg, $alreadyPickedReg, $expensiveReg, $cheapReg1, $cheapReg2, $cheapReg3];
        $allPicks = [$filledPick, $currentPick];

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('findBy')->willReturn($allRegistrations);
        $regRepo->method('find')->willReturnCallback(
            static fn (int $id): ?TournamentRegistration => match ($id) {
                201 => $expensiveReg,
                202 => $cheapReg1,
                203 => $cheapReg2,
                default => null,
            }
        );

        $teamRepo = $this->createStub(EntityRepository::class);
        $teamRepo->method('findBy')->willReturn([$team]);

        $pickRepo = $this->createStub(EntityRepository::class);
        $pickRepo->method('findBy')->willReturn($allPicks);
        $pickRepo->method('find')->willReturn($currentPick);
        // Симулируем, что текущий пик — последний открытый слот в турнире
        $pickRepo->method('count')->willReturn(1);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $fn): mixed => $fn()
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                TournamentRegistration::class => $regRepo,
                DraftTeam::class => $teamRepo,
                DraftPick::class => $pickRepo,
                default => throw new \InvalidArgumentException($class),
            }
        );

        $roleResolver = new DraftRoleResolver();
        $processor = new DraftPickProcessor($em, $this->makeStateBuilder($em, $roleResolver), $roleResolver);

        // 1. Попытка взять Challenger за 10 очков при остатке 11 и 2 слотах после пика (минимум 2 + 2 = 4) блокируется
        try {
            $processor->makePick($tournament, 201, 'jg');
            self::fail('Ожидалось исключение о нехватке резерва бюджета.');
        } catch (\RuntimeException $e) {
            self::assertSame('Недостаточно бюджета команды с учётом оставшихся слотов.', $e->getMessage());
        }

        // 2. Пик доступного игрока за 2 очка проходит, назначает нормализованную роль и переводит турнир в active
        $resultPick = $processor->makePick($tournament, 202, 'jg');

        self::assertSame($cheapReg1, $resultPick->getRegistration());
        self::assertSame(1, $resultPick->getCost());
        self::assertSame('jungle', $resultPick->getAssignedRole());
        self::assertSame('active', $tournament->getStatus());
    }

    #[TestDox('Автопик до завершения драфта распределяет сильнейших игроков по очереди команд')]
    public function testAutoPickCompletesQueueInTierPriorityOrder(): void
    {
        $tournament = new Tournament();
        $tournament->setName('Nexus AutoDraft');
        $tournament->setStatus('draft');
        $tournament->setDraftMode('free');
        $this->setEntityId($tournament, 2);

        $cap1 = $this->makeRegistration($tournament, 10, 'Cap1#EUW', 'Platinum I');
        $cap2 = $this->makeRegistration($tournament, 11, 'Cap2#EUW', 'Platinum II');
        $diamondPool = $this->makeRegistration($tournament, 20, 'DiamondAce#EUW', 'Diamond II (50 LP)');
        $goldPool = $this->makeRegistration($tournament, 21, 'GoldPlayer#EUW', 'Gold III (10 LP)');

        $team1 = new DraftTeam();
        $team1->setTournament($tournament);
        $team1->setName('Blue');
        $team1->setSeedOrder(1);
        $team1->setCaptain($cap1);
        $team1->setCaptainRole('top');
        $this->setEntityId($team1, 1);

        $team2 = new DraftTeam();
        $team2->setTournament($tournament);
        $team2->setName('Red');
        $team2->setSeedOrder(2);
        $team2->setCaptain($cap2);
        $team2->setCaptainRole('middle');
        $this->setEntityId($team2, 2);

        $pick1 = new DraftPick();
        $pick1->setTeam($team1);
        $pick1->setPickNumber(1);
        $pick1->setRoundNumber(1);
        $this->setEntityId($pick1, 101);

        $pick2 = new DraftPick();
        $pick2->setTeam($team2);
        $pick2->setPickNumber(2);
        $pick2->setRoundNumber(1);
        $this->setEntityId($pick2, 102);

        $allPicks = [$pick1, $pick2];

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('findBy')->willReturn([$cap1, $cap2, $diamondPool, $goldPool]);
        $regRepo->method('find')->willReturnCallback(
            static fn (int $id): ?TournamentRegistration => match ($id) {
                20 => $diamondPool,
                21 => $goldPool,
                default => null,
            }
        );

        $teamRepo = $this->createStub(EntityRepository::class);
        $teamRepo->method('findBy')->willReturn([$team1, $team2]);

        $pickRepo = $this->createStub(EntityRepository::class);
        $pickRepo->method('findBy')->willReturn($allPicks);
        $pickRepo->method('find')->willReturnCallback(
            static fn (int $id): ?DraftPick => match ($id) {
                101 => $pick1,
                102 => $pick2,
                default => null,
            }
        );
        $pickRepo->method('count')->willReturnCallback(
            static fn (): int => count(array_filter($allPicks, static fn (DraftPick $p): bool => $p->getRegistration() === null))
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $fn): mixed => $fn()
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                TournamentRegistration::class => $regRepo,
                DraftTeam::class => $teamRepo,
                DraftPick::class => $pickRepo,
                default => throw new \InvalidArgumentException($class),
            }
        );

        $roleResolver = new DraftRoleResolver();
        $processor = new DraftPickProcessor($em, $this->makeStateBuilder($em, $roleResolver), $roleResolver);

        $picksMade = $processor->autoPick($tournament, true);

        self::assertSame(2, $picksMade);
        self::assertSame($diamondPool, $pick1->getRegistration());
        self::assertSame($goldPool, $pick2->getRegistration());
        self::assertSame('active', $tournament->getStatus());
    }

    #[TestDox('Перестановка ролей при переводе игрока на линию, занятую капитаном')]
    public function testAssignMemberRoleSwapsRolesWhenTargetSlotIsOccupiedByCaptain(): void
    {
        $tournament = new Tournament();
        $this->setEntityId($tournament, 1);

        $captainReg = new TournamentRegistration();
        $this->setEntityId($captainReg, 100);

        $pickedReg = new TournamentRegistration();
        $this->setEntityId($pickedReg, 200);

        $team = new DraftTeam();
        $team->setTournament($tournament);
        $team->setCaptain($captainReg);
        $team->setCaptainRole('middle');
        $this->setEntityId($team, 10);

        $pick = new DraftPick();
        $pick->setTeam($team);
        $pick->setRegistration($pickedReg);
        $pick->setAssignedRole('jungle');
        $this->setEntityId($pick, 50);

        $teamRepo = $this->createStub(EntityRepository::class);
        $teamRepo->method('find')->willReturn($team);

        $pickRepo = $this->createStub(EntityRepository::class);
        $pickRepo->method('findBy')->willReturn([$pick]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $fn): mixed => $fn()
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                DraftTeam::class => $teamRepo,
                DraftPick::class => $pickRepo,
                default => throw new \InvalidArgumentException($class),
            }
        );
        $em->expects(self::once())->method('flush');

        $roleResolver = new DraftRoleResolver();
        $processor = new DraftPickProcessor($em, $this->makeStateBuilder($em, $roleResolver), $roleResolver);

        $processor->assignMemberRole($tournament, 10, 200, 'mid');

        self::assertSame('middle', $pick->getAssignedRole());
        self::assertSame('jungle', $team->getCaptainRole());
    }

    #[TestDox('Несуществующая роль отклоняется с InvalidArgumentException')]
    public function testAssignMemberRoleRejectsInvalidRoleName(): void
    {
        $tournament = new Tournament();
        $this->setEntityId($tournament, 1);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $fn): mixed => $fn()
        );

        $roleResolver = new DraftRoleResolver();
        $processor = new DraftPickProcessor($em, $this->makeStateBuilder($em, $roleResolver), $roleResolver);

        $this->expectException(\InvalidArgumentException::class);
        $processor->assignMemberRole($tournament, 10, 200, 'coach');
    }
}
