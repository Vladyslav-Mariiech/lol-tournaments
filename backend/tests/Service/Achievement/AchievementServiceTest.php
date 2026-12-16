<?php

declare(strict_types=1);

namespace App\Tests\Service\Achievement;

use App\Entity\DraftPick;
use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentBracket;
use App\Entity\TournamentMatch;
use App\Entity\TournamentRegistration;
use App\Entity\User;
use App\Entity\UserAchievement;
use App\Service\Achievement\AchievementService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Система достижений и титулов игроков (AchievementService)')]
final class AchievementServiceTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function makeUser(int $id, string $username, ?string $discordId = null): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setDiscordId($discordId ?? (string) (500000 + $id));
        $this->setEntityId($user, $id);
        return $user;
    }

    /**
     * @param array<string, EntityRepository<object>> $repos
     * @param list<UserAchievement> $persisted
     */
    private function createServiceWithStorage(array $repos, array &$persisted): AchievementService
    {
        $uow = $this->createStub(UnitOfWork::class);
        $uow->method('getScheduledEntityInsertions')->willReturnCallback(
            static function () use (&$persisted): array {
                return $persisted;
            }
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): object => $repos[$class] ?? throw new \InvalidArgumentException($class)
        );
        $em->method('persist')->willReturnCallback(
            static function (object $entity) use (&$persisted): void {
                if ($entity instanceof UserAchievement) {
                    $persisted[] = $entity;
                }
            }
        );

        return new AchievementService($em);
    }

    #[TestDox('Достижение «Первый пик» выдаётся только за 1-й пик драфта и игнорирует ботов')]
    public function testOnDraftPickMadeUnlocksFirstOverallPickOnlyForPickOneAndSkipsBots(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE Spring Cup');
        $this->setEntityId($tournament, 10);

        $realUser = $this->makeUser(1, 'FirstPickStar');
        $botUser = $this->makeUser(2, 'BotPlayer', 'dev_bot_99');

        $reg1 = new TournamentRegistration();
        $reg1->setUser($realUser);

        $botReg = new TournamentRegistration();
        $botReg->setUser($botUser);

        $pick1 = new DraftPick();
        $pick1->setPickNumber(1);
        $pick1->setRegistration($reg1);

        $pick2 = new DraftPick();
        $pick2->setPickNumber(2);
        $pick2->setRegistration($reg1);

        $botPick1 = new DraftPick();
        $botPick1->setPickNumber(1);
        $botPick1->setRegistration($botReg);

        $achRepo = $this->createStub(EntityRepository::class);
        $achRepo->method('findOneBy')->willReturn(null);

        /** @var list<UserAchievement> $persisted */
        $persisted = [];
        $service = $this->createServiceWithStorage([UserAchievement::class => $achRepo], $persisted);

        // Пик #2 и бот на пике #1 не должны выдавать награду
        $service->onDraftPickMade($tournament, $pick2);
        $service->onDraftPickMade($tournament, $botPick1);
        self::assertCount(0, $persisted);

        // Пик #1 реального игрока выдаёт FIRST_OVERALL_PICK (повторный вызов не дублирует)
        $service->onDraftPickMade($tournament, $pick1);
        $service->onDraftPickMade($tournament, $pick1);

        self::assertCount(1, $persisted);
        self::assertSame(AchievementService::CODE_FIRST_OVERALL_PICK, $persisted[0]->getCode());
        self::assertSame($realUser, $persisted[0]->getUser());
        self::assertSame(10, $persisted[0]->getTournamentId());
    }

    #[TestDox('После финала победители получают Champion, Finalist и Undefeated Run, а финалисты — Finalist')]
    public function testOnBracketCompletedAwardsChampionFinalistAndUndefeatedRun(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE Major');
        $this->setEntityId($tournament, 20);

        $champCaptain = $this->makeUser(11, 'ChampCap');
        $champMate = $this->makeUser(12, 'ChampMid');
        $runnerUpCap = $this->makeUser(21, 'FinalistCap');

        $capReg = new TournamentRegistration();
        $capReg->setUser($champCaptain);

        $mateReg = new TournamentRegistration();
        $mateReg->setUser($champMate);

        $runnerReg = new TournamentRegistration();
        $runnerReg->setUser($runnerUpCap);

        $champTeam = new DraftTeam();
        $champTeam->setCaptain($capReg);
        $this->setEntityId($champTeam, 101);

        $runnerTeam = new DraftTeam();
        $runnerTeam->setCaptain($runnerReg);
        $this->setEntityId($runnerTeam, 102);

        $pickMate = new DraftPick();
        $pickMate->setTeam($champTeam);
        $pickMate->setRegistration($mateReg);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setStatus('completed');
        $bracket->setChampionTeam($champTeam);
        $bracket->setRunnerUpTeam($runnerTeam);

        // Чемпион выиграл все сыгранные матчи (без поражений)
        $finalMatch = new TournamentMatch();
        $finalMatch->setTeamA($champTeam);
        $finalMatch->setTeamB($runnerTeam);
        $finalMatch->setWinner($champTeam);
        $finalMatch->setStatus('completed');

        $pickRepo = $this->createStub(EntityRepository::class);
        $pickRepo->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => ($criteria['team'] ?? null) === $champTeam ? [$pickMate] : []
        );

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('findBy')->willReturn([]);
        $regRepo->method('count')->willReturn(1);

        $achRepo = $this->createStub(EntityRepository::class);
        $achRepo->method('findOneBy')->willReturn(null);

        /** @var list<UserAchievement> $persisted */
        $persisted = [];
        $service = $this->createServiceWithStorage([
            DraftPick::class => $pickRepo,
            TournamentRegistration::class => $regRepo,
            UserAchievement::class => $achRepo,
        ], $persisted);

        $service->onBracketCompleted($tournament, $bracket, [$finalMatch]);

        $byUser = [];
        foreach ($persisted as $ach) {
            $byUser[$ach->getUser()?->getId()][] = $ach->getCode();
        }

        // Оба игрока команды-чемпиона получают CHAMPION, FINALIST и UNDEFEATED_RUN
        self::assertEqualsCanonicalizing(
            [
                AchievementService::CODE_TOURNAMENT_CHAMPION,
                AchievementService::CODE_TOURNAMENT_FINALIST,
                AchievementService::CODE_UNDEFEATED_RUN,
            ],
            $byUser[11] ?? []
        );
        self::assertEqualsCanonicalizing(
            [
                AchievementService::CODE_TOURNAMENT_CHAMPION,
                AchievementService::CODE_TOURNAMENT_FINALIST,
                AchievementService::CODE_UNDEFEATED_RUN,
            ],
            $byUser[12] ?? []
        );

        // Финалист получает только FINALIST
        self::assertSame(
            [AchievementService::CODE_TOURNAMENT_FINALIST],
            $byUser[21] ?? []
        );
    }

    #[TestDox('Undefeated Run не выдаётся чемпиону, если он проигрывал матч в верхней сетке')]
    public function testOnBracketCompletedSkipsUndefeatedRunWhenChampionLostEarlierMatch(): void
    {
        $tournament = new Tournament();
        $tournament->setName('ACE Double Elim');
        $this->setEntityId($tournament, 30);

        $champUser = $this->makeUser(31, 'LowerBracketHero');
        $champReg = new TournamentRegistration();
        $champReg->setUser($champUser);

        $champTeam = new DraftTeam();
        $champTeam->setCaptain($champReg);
        $this->setEntityId($champTeam, 201);

        $otherTeam = new DraftTeam();
        $this->setEntityId($otherTeam, 202);

        $bracket = new TournamentBracket();
        $bracket->setTournament($tournament);
        $bracket->setStatus('completed');
        $bracket->setChampionTeam($champTeam);

        // Поражение в верхней сетке + победа в гранд-финале
        $wbLoss = new TournamentMatch();
        $wbLoss->setTeamA($champTeam);
        $wbLoss->setTeamB($otherTeam);
        $wbLoss->setWinner($otherTeam);
        $wbLoss->setStatus('completed');

        $gfWin = new TournamentMatch();
        $gfWin->setTeamA($otherTeam);
        $gfWin->setTeamB($champTeam);
        $gfWin->setWinner($champTeam);
        $gfWin->setStatus('completed');

        $pickRepo = $this->createStub(EntityRepository::class);
        $pickRepo->method('findBy')->willReturn([]);

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('findBy')->willReturn([]);

        $achRepo = $this->createStub(EntityRepository::class);
        $achRepo->method('findOneBy')->willReturn(null);

        /** @var list<UserAchievement> $persisted */
        $persisted = [];
        $service = $this->createServiceWithStorage([
            DraftPick::class => $pickRepo,
            TournamentRegistration::class => $regRepo,
            UserAchievement::class => $achRepo,
        ], $persisted);

        $service->onBracketCompleted($tournament, $bracket, [$wbLoss, $gfWin]);

        $codes = array_map(static fn (UserAchievement $a): string => $a->getCode(), $persisted);
        self::assertContains(AchievementService::CODE_TOURNAMENT_CHAMPION, $codes);
        self::assertContains(AchievementService::CODE_TOURNAMENT_FINALIST, $codes);
        self::assertNotContains(AchievementService::CODE_UNDEFEATED_RUN, $codes);
    }

    #[TestDox('Прогресс ветерана повышает ранг (bronze -> master) и сортирует значки по приоритету')]
    public function testSyncVeteranMilestoneEscalatesTiersAndSummaryOrdersBadges(): void
    {
        $user = $this->makeUser(41, 'VeteranPlayer');
        $regCount = 2;

        $regRepo = $this->createStub(EntityRepository::class);
        $regRepo->method('count')->willReturnCallback(
            static function () use (&$regCount): int {
                return $regCount;
            }
        );

        /** @var list<UserAchievement> $persisted */
        $persisted = [];
        $achRepo = $this->createStub(EntityRepository::class);
        $achRepo->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use (&$persisted): ?UserAchievement {
                foreach ($persisted as $item) {
                    if ($item->getCode() === ($criteria['code'] ?? null)) {
                        return $item;
                    }
                }
                return null;
            }
        );
        $achRepo->method('findBy')->willReturnCallback(
            static function () use (&$persisted): array {
                return $persisted;
            }
        );

        $service = $this->createServiceWithStorage([
            TournamentRegistration::class => $regRepo,
            UserAchievement::class => $achRepo,
        ], $persisted);

        // 2 турнира -> bronze
        self::assertTrue($service->syncVeteranMilestone($user, false));
        self::assertSame('bronze', $persisted[0]->getMeta()['tier'] ?? null);

        // 3 турнира -> silver, 5 -> gold, 10 -> master
        $regCount = 3;
        self::assertTrue($service->syncVeteranMilestone($user, false));
        self::assertSame('silver', $persisted[0]->getMeta()['tier'] ?? null);

        $regCount = 5;
        self::assertTrue($service->syncVeteranMilestone($user, false));
        self::assertSame('gold', $persisted[0]->getMeta()['tier'] ?? null);

        $regCount = 10;
        self::assertTrue($service->syncVeteranMilestone($user, false));
        self::assertSame('master', $persisted[0]->getMeta()['tier'] ?? null);

        // Добавляем чемпионский бейдж и проверяем сортировку в summary (CHAMPION выше VETERAN)
        $champAch = new UserAchievement();
        $champAch->setUser($user);
        $champAch->setCode(AchievementService::CODE_TOURNAMENT_CHAMPION);
        $champAch->setTournamentId(99);
        $champAch->setTournamentName('ACE Finals');
        $persisted[] = $champAch;

        $summary = $service->getUserAchievementsSummary($user);
        self::assertCount(2, $summary);
        self::assertSame(AchievementService::CODE_TOURNAMENT_CHAMPION, $summary[0]['code']);
        self::assertSame(AchievementService::CODE_ARENA_VETERAN, $summary[1]['code']);
        self::assertSame('master', $summary[1]['tier']);
        self::assertSame(10, $summary[1]['count']);
    }
}
