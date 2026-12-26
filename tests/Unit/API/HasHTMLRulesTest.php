<?php

namespace ST_system\Tests\Unit\API;

use PHPUnit\Framework\TestCase;
use ST_system\API\Drivers\Traits\HasHTMLRules;

final class HasHTMLRulesTest extends TestCase {

    private array $server;

    protected function setUp(): void {
        $this->server = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'example.com';
        $_SERVER['HTTPS']     = 'on';
    }

    protected function tearDown(): void {
        $_SERVER = $this->server;
    }

    private function normalize(string $url): string {
        $rules = new class {
            use HasHTMLRules;

            protected static function getHtmlRules(): array { return ['a' => true]; }

            public static function url(string $url): string { return self::normalize_url($url); }
        };

        return $rules::url($url);
    }

    /** @dataProvider urls */
    public function testNormalizeUrl(string $url, string $expected): void {
        self::assertSame($expected, $this->normalize($url));
    }

    public static function urls(): array {
        return [
            'относительный'   => ['/catalog/', 'https://example.com/catalog/'],
            'без слеша'       => ['catalog/', 'https://example.com/catalog/'],
            'полный'          => ['http://example.org/a', 'http://example.org/a'],
            'почта'           => ['mailto:info@example.com', 'mailto:info@example.com'],
            'телефон'         => ['tel:+421900123456', 'tel:+421900123456'],
        ];
    }

    public function testRelativeUrlWithoutHost(): void {
        unset($_SERVER['HTTP_HOST']);

        self::assertSame('/catalog/', $this->normalize('/catalog/'));
    }
}
