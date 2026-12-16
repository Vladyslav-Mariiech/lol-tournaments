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
        $stateBuilder = new DraftStateBuilder(
            $em,
            new RankTierResolver(),
            $roleResolver,
            $this->createStub(CacheInterface::class),
            $this->createStub(HttpClientInterface::class),
        );

        $processor = new DraftPickProcessor($em, $stateBuilder, $roleResolver);

        // Переводим лесника (200) на мид, где стоит капитан (100) — роли должны поменяться местами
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
        $stateBuilder = new DraftStateBuilder(
            $em,
            new RankTierResolver(),
            $roleResolver,
            $this->createStub(CacheInterface::class),
            $this->createStub(HttpClientInterface::class),
        );

        $processor = new DraftPickProcessor($em, $stateBuilder, $roleResolver);

        $this->expectException(\InvalidArgumentException::class);
        $processor->assignMemberRole($tournament, 10, 200, 'coach');
    }
}
