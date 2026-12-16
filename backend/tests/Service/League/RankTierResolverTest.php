<?php

declare(strict_types=1);

namespace App\Tests\Service\League;

use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Service\League\RankTierResolver;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Определение рангов и расчёт стоимости игроков (RankTierResolver)')]
final class RankTierResolverTest extends TestCase
{
    #[TestDox('Нормализация строковых рангов, слагов и числового порядка тиров')]
    public function testExtractTierSlugAndOrderNormalizeVariousRankFormats(): void
    {
        $resolver = new RankTierResolver();

        self::assertSame('Diamond', $resolver->extractTier('Diamond II (50 LP)'));
        self::assertSame('Master', $resolver->extractTier('  master (130 lp) '));
        self::assertSame('Unranked', $resolver->extractTier(null));
        self::assertSame('Unranked', $resolver->extractTier(''));
        self::assertSame('Unranked', $resolver->extractTier('UnknownDivision IV'));

        self::assertSame('diamond', $resolver->getTierSlug('Diamond I'));
        self::assertSame('unranked', $resolver->getTierSlug(null));

        self::assertSame(0, $resolver->getTierOrder('Unranked'));
        self::assertSame(4, $resolver->getTierOrder('Gold III'));
        self::assertSame(7, $resolver->getTierOrder('Diamond IV'));
        self::assertSame(10, $resolver->getTierOrder('Challenger (950 LP)'));
    }

    #[TestDox('Расчёт стоимости в budget и free драфте с кастомной сеткой цен и customCost')]
    public function testBudgetAndFreeDraftCostCalculationWithOverrides(): void
    {
        $resolver = new RankTierResolver();

        // Free draft всегда возвращает 0, даже при наличии customCost
        $freeTournament = $this->createStub(Tournament::class);
        $freeTournament->method('getDraftMode')->willReturn('free');
        $freeTournament->method('getRankCosts')->willReturn(['Diamond' => 10]);

        $regWithCustom = new TournamentRegistration();
        $regWithCustom->setLolRank('Diamond I');
        $regWithCustom->setCustomCost(5);

        self::assertSame(0, $resolver->getRankCost($freeTournament, 'Challenger'));
        self::assertSame(0, $resolver->getRegistrationCost($freeTournament, $regWithCustom));

        // Budget draft с кастомной сеткой цен и ручным customCost
        $budgetTournament = $this->createStub(Tournament::class);
        $budgetTournament->method('getDraftMode')->willReturn('budget');
        $budgetTournament->method('getRankCosts')->willReturn([
            'Diamond' => 12,
            'Emerald' => 5,
        ]);

        self::assertSame(12, $resolver->getRankCost($budgetTournament, 'Diamond II (44 LP)'));
        self::assertSame(5, $resolver->getRankCost($budgetTournament, 'Emerald IV'));
        // Непереопределённые ранги берутся из DEFAULT_RANK_COSTS
        self::assertSame(9, $resolver->getRankCost($budgetTournament, 'Master (20 LP)'));
        self::assertSame(1, $resolver->getRankCost($budgetTournament, null));

        // customCost перекрывает цену по рангу, включая 0
        self::assertSame(5, $resolver->getRegistrationCost($budgetTournament, $regWithCustom));

        $regZeroCost = new TournamentRegistration();
        $regZeroCost->setLolRank('Master');
        $regZeroCost->setCustomCost(0);
        self::assertSame(0, $resolver->getRegistrationCost($budgetTournament, $regZeroCost));

        // Если в rankCosts сохранены одни нули — откатываемся к DEFAULT_RANK_COSTS
        $zeroedTournament = $this->createStub(Tournament::class);
        $zeroedTournament->method('getDraftMode')->willReturn('budget');
        $zeroedTournament->method('getRankCosts')->willReturn(['Diamond' => 0, 'Gold' => 0]);
        self::assertSame(7, $resolver->getRankCost($zeroedTournament, 'Diamond III'));
    }
}
