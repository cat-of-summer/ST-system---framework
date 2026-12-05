<?php

namespace ST_system\Tests\Unit\API\Parsers;

use ST_system\API\Drivers\Parsers\YandexReviews\OrganizationReviewsParser;
use ST_system\Tests\Support\StubServer;
use ST_system\Tests\TestCase;

final class OrganizationReviewsParserTest extends TestCase {

    protected function setUp(): void {
        if (!extension_loaded('curl'))
            $this->markTestSkipped('ext-curl не установлен');

        OrganizationReviewsParser::setConfig([
            'base_url'  => StubServer::app(dirname(__DIR__, 3).'/Support/yandex-maps-router.php'),
            'delay'     => 0,
            'api'       => true,
            'max_pages' => 0,
        ]);
    }

    public function testAllPagesThroughApiWithoutSlug(): void {
        $result = OrganizationReviewsParser::create()->fetch(['organization_id' => '100']);

        $this->assertSame('api', $result['source']);
        $this->assertSame(['total' => 3, 'loaded' => [1, 2, 3]], $result['pages']);
        $this->assertCount(6, $result['reviews']);
        $this->assertSame(['r1-1', 'r1-2', 'r2-1', 'r2-2', 'r3-1', 'r3-2'], array_column($result['reviews'], 'id'));
        $this->assertSame('Барбершоп', $result['organization']['title']);
        $this->assertSame(6, $result['organization']['reviews_count']);
        $this->assertSame('barber', $result['organization']['slug']);
        $this->assertSame(['text' => 'Спасибо!', 'date' => '2026-09-01T00:00:00.000Z'], $result['reviews'][0]['reply']);
        $this->assertSame('https://avatars.example/islands-200', $result['reviews'][0]['author']['avatar']);
    }

    public function testAspectsAreCompact(): void {
        $result = OrganizationReviewsParser::create()->fetch(['organization_id' => '100', 'page' => 1]);

        $this->assertSame([['text' => 'Персонал', 'count' => 6, 'positive' => 5, 'neutral' => 0, 'negative' => 1]], $result['aspects']);
    }

    public function testMaxPagesLimitsLoadedPages(): void {
        OrganizationReviewsParser::setConfig(['max_pages' => 2]);

        $result = OrganizationReviewsParser::create()->fetch(['organization_id' => '100']);

        $this->assertSame(['total' => 3, 'loaded' => [1, 2]], $result['pages']);
        $this->assertCount(4, $result['reviews']);
    }

    public function testSsrFallbackWithoutApi(): void {
        OrganizationReviewsParser::setConfig(['api' => false]);

        $result = OrganizationReviewsParser::create()->fetch(['organization_id' => '100']);

        $this->assertSame('state', $result['source']);
        $this->assertCount(6, $result['reviews']);
    }

    public function testStopWhenStopsRelevancePages(): void {
        $seen   = [];
        $result = OrganizationReviewsParser::create()
            ->stopWhen(function (array $reviews, int $page) use (&$seen) {
                $seen[] = $page;
                return in_array('r2-1', array_column($reviews, 'id'), true);
            })
            ->fetch(['organization_id' => '100']);

        $this->assertSame([1, 2], $seen);
        $this->assertSame(['total' => 3, 'loaded' => [1, 2]], $result['pages']);
        $this->assertCount(4, $result['reviews']);
    }

    public function testStopWhenOnHtmlPageSkipsRequests(): void {
        $result = OrganizationReviewsParser::create()
            ->stopWhen(fn(array $reviews, int $page) => true)
            ->fetch(['organization_id' => '100']);

        $this->assertSame('state', $result['source']);
        $this->assertSame([1], $result['pages']['loaded']);
    }

    public function testStopWhenWithByTimeThroughApi(): void {
        $result = OrganizationReviewsParser::create()
            ->stopWhen(fn(array $reviews, int $page) => $page === 1)
            ->fetch(['organization_id' => '100', 'ranking' => 'by_time']);

        $this->assertSame('api', $result['source']);
        $this->assertSame([1], $result['pages']['loaded']);
        $this->assertSame(['r1-1', 'r1-2'], array_column($result['relevant'], 'id'));
    }

    public function testSsrFallbackForByTimeIgnoresStopWhen(): void {
        OrganizationReviewsParser::setConfig(['api' => false]);

        $result = OrganizationReviewsParser::create()
            ->stopWhen(fn(array $reviews, int $page) => true)
            ->fetch(['organization_id' => '100', 'ranking' => 'by_time']);

        $this->assertSame([1, 2, 3], $result['pages']['loaded']);
        $dates = array_column($result['reviews'], 'date');
        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates);
    }

    public function testOrganizationWithoutReviews(): void {
        $result = OrganizationReviewsParser::create()->fetch(['organization_id' => '400']);

        $this->assertSame('state', $result['source']);
        $this->assertSame([], $result['reviews']);
        $this->assertSame(0, $result['organization']['reviews_count']);
    }

    public function testCaptchaThrows(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('капчу');

        OrganizationReviewsParser::create()->fetch(['organization_id' => '200']);
    }

    public function testTooManyRequestsThrows(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 429');

        OrganizationReviewsParser::create()->fetch(['organization_id' => '429']);
    }

    public function testPageWithoutDataThrows(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('нет данных отзывов');

        OrganizationReviewsParser::create()->fetch(['organization_id' => '300']);
    }

    public function testInvalidInput(): void {
        $this->expectException(\InvalidArgumentException::class);

        OrganizationReviewsParser::create()->fetch(['organization_id' => 'abc']);
    }
}
