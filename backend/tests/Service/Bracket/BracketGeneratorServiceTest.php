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

    /**
     * @param list<DraftTeam> $teams
     * @param list<TournamentMatch> $persistedMatches
     */
    private function createGeneratorEntityManager(
        TournamentBracket $bracket,
        array $teams,
        array &$persistedMatches,
    ): EntityManagerInterface {
        $bracketRepo = $this->createStub(EntityRepository::class);
        $bracketRepo->method('findOneBy')->willReturn($bracket);

        $teamRepo = $this->createStub(EntityRepository::class);
        $teamRepo->method('findBy')->willReturn($teams);

        $matchRepo = $this->createStub(EntityRepository::class);
        $matchRepo->method('findBy')->willReturnCallback(
            static function () use (&$persistedMatches): array {
                return $persistedMatches;
            }
        );

        $emptyRepo = $this->createStub(EntityRepository::class);
        $emptyRepo->method('findBy')->willReturn([]);
        $emptyRepo->method('findOneBy')->willReturn(null);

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
                TournamentMatch::class => $matchRepo,
                default => $emptyRepo,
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

        return $em;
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

        /** @var list<TournamentMatch> $persistedMatches */
        $persistedMatches = [];
        $em = $this->createGeneratorEntityManager($bracket, [$team1, $team2, $team3], $persistedMatches);

        $service = new BracketGeneratorService(
            $em,
            new RankTierResolver(),
            new AchievementService($em),
        );

        $resultBracket = $service->generateBracket($tournament, 1, 3);

        self::assertSame('active', $resultBracket->getStatus());
        self::assertSame('active', $tournament->getStatus());
        self::assertCount(3, $persistedMatches);

        $semi1 = $persistedMatches[0];
        self::assertTrue($semi1->isBye());
        self::assertSame('bye', $semi1->getStatus());
        self::assertSame($team1, $semi1->getWinner());

        $semi2 = $persistedMatches[1];
        self::assertFalse($semi2->isBye());
        self::assertSame('ready', $semi2->getStatus());
        self::assertSame($team2, $semi2->getTeamA());
        self::assertSame($team3, $semi2->getTeamB());

        $final = $persistedMatches[2];
        self::assertSame($team1, $final->getTeamA());
        self::assertNull($final->getTeamB());
        self::assertSame(3, $final->getBestOf());
    }

    #[TestDox('Double Elimination отправляет проигравших в нижнюю сетку и завершает турнир после гранд-финала')]
    public function testDoubleEliminationRoutesLosersToLowerBracketAndCompletesGrandFinal(): void
    {
        $tournament = new Tournament();
        $tournament->setName('Nexus Double Elim');
        $tournament->setStatus('draft');
        $this->setEntityId($tournament, 3);

        $t1 = $this->makeTeam($tournament, 301, 'Seed 1', 1);
        $t2 = $this->makeTeam($tournament, 302, 'Seed 2', 2);
        $t3 = $this->makeTeam($tournament, 303, 'Seed 3', 3);
        $t4 = $this->makeTeam($tournament, 304, 'Seed 4', 4);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setFormat('double_elimination');
        $bracket->setSeedingMode('draft_order');
        $bracket->setSeedTeamIds([301, 302, 303, 304]);
        $bracket->setStatus('seeding');
        $this->setEntityId($bracket, 3);

        /** @var list<TournamentMatch> $matches */
        $matches = [];
        $em = $this->createGeneratorEntityManager($bracket, [$t1, $t2, $t3, $t4], $matches);

        $service = new BracketGeneratorService(
            $em,
            new RankTierResolver(),
            new AchievementService($em),
        );

        $service->generateBracket($tournament, 1, 3);

        // Для 4 команд в Double Elimination создаётся 6 матчей:
        // 2 полуфинала WB, финал WB, 2 раунда LB и гранд-финал
        self::assertCount(6, $matches);

        $findMatch = static function (string $stage, int $round, int $number) use (&$matches): TournamentMatch {
            foreach ($matches as $m) {
                if ($m->getStage() === $stage && $m->getRoundNumber() === $round && $m->getMatchNumber() === $number) {
                    return $m;
                }
            }
            throw new \RuntimeException(sprintf('Match %s R%d#%d not found', $stage, $round, $number));
        };

        $wbR1M1 = $findMatch('winners', 1, 1); // #1 vs #4
        $wbR1M2 = $findMatch('winners', 1, 2); // #2 vs #3
        $wbFinal = $findMatch('winners', 2, 1);
        $lbR1 = $findMatch('losers', 1, 1);
        $lbFinal = $findMatch('losers', 2, 1);
        $grandFinal = $findMatch('grand_final', 1, 1);

        // 1. В верхней сетке #1 побеждает #4 (1:0), #3 сенсационно побеждает #2 (1:0)
        $service->reportMatchScore($wbR1M1, 1, 0);
        $service->reportMatchScore($wbR1M2, 0, 1);

        // Проигравшие (#4 и #2) попали в 1-й раунд нижней сетки
        self::assertSame($t4, $lbR1->getTeamA());
        self::assertSame($t2, $lbR1->getTeamB());
        self::assertSame('ready', $lbR1->getStatus());

        // 2. В нижней сетке #2 выбивает #4 (1:0) и проходит в финал нижней сетки
        $service->reportMatchScore($lbR1, 0, 1);
        self::assertSame($t2, $lbFinal->getTeamA());

        // 3. В финале верхней сетки #1 обыгрывает #3 (1:0): #1 идёт в гранд-финал, #3 падает в финал нижней сетки
        $service->reportMatchScore($wbFinal, 1, 0);
        self::assertSame($t1, $grandFinal->getTeamA());
        self::assertSame($t3, $lbFinal->getTeamB());
        self::assertSame('ready', $lbFinal->getStatus());

        // 4. #2 берёт реванш у #3 в финале нижней сетки (1:0) и выходит в гранд-финал против #1
        $service->reportMatchScore($lbFinal, 1, 0);
        self::assertSame($t2, $grandFinal->getTeamB());
        self::assertSame('ready', $grandFinal->getStatus());

        // 5. Гранд-финал Bo3: #2 побеждает #1 со счётом 2:1 и становится чемпионом из нижней сетки
        $service->reportMatchScore($grandFinal, 1, 2);

        self::assertSame('completed', $bracket->getStatus());
        self::assertSame('completed', $tournament->getStatus());
        self::assertSame($t2, $bracket->getChampionTeam());
        self::assertSame($t1, $bracket->getRunnerUpTeam());
        self::assertSame($t3, $bracket->getThirdPlaceTeam());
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

        $service->reportMatchScore($semi, 1, 2);

        self::assertSame('completed', $semi->getStatus());
        self::assertSame($teamB, $semi->getWinner());
        self::assertSame($teamB, $final->getTeamA());
        self::assertSame(2, $final->getSeedA());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MATCH_INVALID_SCORE');
        $service->reportMatchScore($semi, 3, 0);
    }
}
