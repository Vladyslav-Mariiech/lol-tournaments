<?php

declare(strict_types=1);

namespace App\Tests\Service\Bracket;

use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentBracket;
use App\Entity\TournamentMatch;
use App\Service\Achievement\AchievementService;
use App\Service\Bracket\BracketGeneratorService;
use App\Service\League\RankTierResolver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\FilterCollection;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Генерация турнирной сетки и проведение матчей (BracketGeneratorService)')]
final class BracketGeneratorServiceTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function makeTeam(Tournament $tournament, int $id, string $name, int $seedOrder): DraftTeam
    {
        $team = new DraftTeam();
        $team->setTournament($tournament);
        $team->setName($name);
        $team->setSeedOrder($seedOrder);
        $this->setEntityId($team, $id);
        return $team;
    }

    #[TestDox('Стандартный посев распределяет сильных участников по разным половинам сетки')]
    public function testBuildStandardSeedOrderProducesBalancedBracket(): void
    {
        self::assertSame([1, 2], BracketGeneratorService::buildStandardSeedOrder(2));
        self::assertSame([1, 4, 2, 3], BracketGeneratorService::buildStandardSeedOrder(4));
        self::assertSame([1, 8, 4, 5, 2, 7, 3, 6], BracketGeneratorService::buildStandardSeedOrder(8));
    }

    #[TestDox('Single Elimination на 3 команды автоматически проводит 1-й посев через BYE в финал')]
    public function testGenerateSingleEliminationWithThreeTeamsPropagatesByeToFinal(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE 3-Team Cup');
        $tournament->setStatus('draft');
        $this->setEntityId($tournament, 1);

        $team1 = $this->makeTeam($tournament, 101, 'Top Seed', 1);
        $team2 = $this->makeTeam($tournament, 102, 'Second Seed', 2);
        $team3 = $this->makeTeam($tournament, 103, 'Third Seed', 3);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setFormat('single_elimination');
        $bracket->setSeedingMode('draft_order');
        $bracket->setSeedTeamIds([101, 102, 103]);
        $bracket->setStatus('seeding');
        $this->setEntityId($bracket, 1);

        $bracketRepo = $this->createStub(EntityRepository::class);
        $bracketRepo->method('findOneBy')->willReturn($bracket);

        $teamRepo = $this->createStub(EntityRepository::class);
        $teamRepo->method('findBy')->willReturn([$team1, $team2, $team3]);

        $reflectionService = new RuntimeReflectionService();

        $bracketMeta = new ClassMetadata(TournamentBracket::class);
        $bracketMeta->initializeReflection($reflectionService);
        $bracketMeta->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);

        $matchMeta = new ClassMetadata(TournamentMatch::class);
        $matchMeta->initializeReflection($reflectionService);
        $matchMeta->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
        $matchMeta->mapManyToOne(['fieldName' => 'bracket', 'targetEntity' => TournamentBracket::class]);

        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('executeStatement')->willReturn(0);

        $uow = $this->createStub(UnitOfWork::class);
        $uow->method('getSingleIdentifierValue')->willReturnCallback(
            static fn (object $entity): mixed => method_exists($entity, 'getId') ? $entity->getId() : null
        );

        /** @var list<TournamentMatch> $persistedMatches */
        $persistedMatches = [];
        $em = $this->createStub(EntityManagerInterface::class);

        $em->method('getConfiguration')->willReturn(new Configuration());
        $em->method('getConnection')->willReturn($connection);
        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('getFilters')->willReturn(new FilterCollection($em));
        $em->method('getClassMetadata')->willReturnCallback(
            static fn (string $class): ClassMetadata => match ($class) {
                TournamentBracket::class => $bracketMeta,
                TournamentMatch::class => $matchMeta,
                default => throw new \InvalidArgumentException($class),
            }
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                TournamentBracket::class => $bracketRepo,
                DraftTeam::class => $teamRepo,
                default => throw new \InvalidArgumentException($class),
            }
        );
        $em->method('createQuery')->willReturnCallback(
            static fn (string $dql = ''): Query => (new Query($em))->setDQL($dql)
        );
        $em->method('persist')->willReturnCallback(
            static function (object $entity) use (&$persistedMatches): void {
                if ($entity instanceof TournamentMatch) {
                    $persistedMatches[] = $entity;
                }
            }
        );

        $service = new BracketGeneratorService(
            $em,
            new RankTierResolver(),
            new AchievementService($em),
        );

        $resultBracket = $service->generateBracket($tournament, 1, 3);

        self::assertSame('active', $resultBracket->getStatus());
        self::assertSame('active', $tournament->getStatus());
        self::assertCount(3, $persistedMatches);

        // Полуфинал 1: #1 против BYE -> #1 автоматически проходит в финал (слот A)
        $semi1 = $persistedMatches[0];
        self::assertTrue($semi1->isBye());
        self::assertSame('bye', $semi1->getStatus());
        self::assertSame($team1, $semi1->getWinner());

        // Полуфинал 2: #2 против #3 -> готов к игре
        $semi2 = $persistedMatches[1];
        self::assertFalse($semi2->isBye());
        self::assertSame('ready', $semi2->getStatus());
        self::assertSame($team2, $semi2->getTeamA());
        self::assertSame($team3, $semi2->getTeamB());

        // Финал: слот A уже занят #1, bestOf = 3
        $final = $persistedMatches[2];
        self::assertSame($team1, $final->getTeamA());
        self::assertNull($final->getTeamB());
        self::assertSame(3, $final->getBestOf());
    }

    #[TestDox('Ввод счёта серии Bo3 продвигает победителя и отклоняет невалидный счёт')]
    public function testReportMatchScoreAdvancesWinnerAndRejectsInvalidScores(): void
    {
        $tournament = new Tournament();
        $this->setEntityId($tournament, 2);

        $teamA = $this->makeTeam($tournament, 201, 'Alpha', 1);
        $teamB = $this->makeTeam($tournament, 202, 'Beta', 2);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setFormat('single_elimination');
        $bracket->setStatus('active');

        $semi = new TournamentMatch();
        $semi->setTournament($tournament);
        $semi->setBracket($bracket);
        $semi->setStage('winners');
        $semi->setRoundNumber(1);
        $semi->setMatchNumber(1);
        $semi->setTeamA($teamA);
        $semi->setSeedA(1);
        $semi->setTeamB($teamB);
        $semi->setSeedB(2);
        $semi->setBestOf(3);
        $semi->setStatus('ready');

        $final = new TournamentMatch();
        $final->setTournament($tournament);
        $final->setBracket($bracket);
        $final->setStage('winners');
        $final->setRoundNumber(2);
        $final->setMatchNumber(1);
        $final->setBestOf(3);
        $final->setStatus('pending');

        $semi->setNextWinnerMatch($final);
        $semi->setNextWinnerSlot('A');

        $matchRepo = $this->createStub(EntityRepository::class);
        $matchRepo->method('findBy')->willReturn([$semi, $final]);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($matchRepo);

        $service = new BracketGeneratorService(
            $em,
            new RankTierResolver(),
            new AchievementService($em),
        );

        // Завершаем серию Bo3 со счётом 2:1 в пользу Beta
        $service->reportMatchScore($semi, 1, 2);

        self::assertSame('completed', $semi->getStatus());
        self::assertSame($teamB, $semi->getWinner());
        self::assertSame($teamB, $final->getTeamA());
        self::assertSame(2, $final->getSeedA());

        // Невалидный счёт для Bo3 (3:0 при максимуме 2 побед) должен отклоняться
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MATCH_INVALID_SCORE');
        $service->reportMatchScore($semi, 3, 0);
    }
}
