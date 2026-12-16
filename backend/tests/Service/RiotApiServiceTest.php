<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RiotApiService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class RiotApiServiceTest extends TestCase
{
    public function testBuildExternalLinksMapsRegionSlugsAndEncodesSpecialCharacters(): void
    {
        $service = new RiotApiService(
            $this->createStub(HttpClientInterface::class),
            'RGAPI-test-key',
            new NullLogger(),
        );

        $euwLinks = $service->buildExternalLinks('Hide on bush#KR1', 'euw1');
        self::assertSame('https://op.gg/lol/summoners/euw/Hide%20on%20bush-KR1', $euwLinks['opgg']);
        self::assertSame('https://www.leagueofgraphs.com/summoner/euw/Hide%20on%20bush-KR1', $euwLinks['leagueOfGraphs']);
        self::assertSame('https://dpm.lol/Hide%20on%20bush-KR1', $euwLinks['dpm']);

        $euneLinks = $service->buildExternalLinks('CookieMonster#ROFL', 'EUN1');
        self::assertSame('https://op.gg/lol/summoners/eune/CookieMonster-ROFL', $euneLinks['opgg']);

        $ruLinks = $service->buildExternalLinks('Игрок#RU1', 'ru');
        self::assertSame(
            'https://op.gg/lol/summoners/ru/' . rawurlencode('Игрок') . '-RU1',
            $ruLinks['opgg'],
        );
    }

    public function testGetPlayerDataRejectsMalformedRiotIdWithoutHttpRequests(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::never())->method('request');

        $service = new RiotApiService($httpClient, 'RGAPI-test-key', new NullLogger());

        self::assertNull($service->getPlayerData('MissingTagLine', 'euw1'));
        self::assertNull($service->getPlayerData('Too#Many#Tags', 'euw1'));
    }

    public function testGetPlayerDataReturnsNullWhenRiotAccountEndpointReturns404(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::once())
            ->method('request')
            ->willReturn($response);

        $service = new RiotApiService($httpClient, 'RGAPI-test-key', new NullLogger());

        self::assertNull($service->getPlayerData('NonExistentPlayer#EUW', 'euw1'));
    }
}
