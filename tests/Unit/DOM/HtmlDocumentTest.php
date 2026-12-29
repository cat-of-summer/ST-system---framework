<?php

namespace ST_system\Tests\Unit\DOM;

use ST_system\DOM\Drivers\Html5Driver;
use ST_system\DOM\Drivers\LibxmlDriver;
use ST_system\DOM\HtmlDocument;
use ST_system\Tests\TestCase;

final class HtmlDocumentTest extends TestCase {

    protected function tearDown(): void {
        HtmlDocument::setConfig(['drivers.default' => '']);

        parent::tearDown();
    }

    public function testPicksDriver(): void {
        $modern = PHP_VERSION_ID >= 80400;

        self::assertSame($modern ? 'html5' : 'libxml', HtmlDocument::getDriver());
        self::assertInstanceOf($modern ? Html5Driver::class : LibxmlDriver::class, HtmlDocument::make('<p>a</p>'));
        self::assertInstanceOf(LibxmlDriver::class, HtmlDocument::make('<p>a</p>', ['driver' => 'libxml']));
        self::assertInstanceOf(LibxmlDriver::class, HtmlDocument::make('<p>a</p>', ['driver' => LibxmlDriver::class]));
    }

    public function testDriverFromConfig(): void {
        HtmlDocument::setConfig(['drivers.default' => 'libxml']);

        self::assertSame('libxml', HtmlDocument::getDriver());
        self::assertInstanceOf(LibxmlDriver::class, HtmlDocument::make('<p>a</p>'));
    }

    public function testUnknownDriver(): void {
        $this->expectException(\RuntimeException::class);
        HtmlDocument::make('<p>a</p>', ['driver' => 'none']);
    }

    public function testUnavailableDriver(): void {
        if (PHP_VERSION_ID >= 80400) self::markTestSkipped('html5 is available');

        $this->expectException(\RuntimeException::class);
        HtmlDocument::make('<p>a</p>', ['driver' => 'html5']);
    }

    public function xpaths(): array {
        return [
            ['//div[@class="div"]', '//<div>[@{class}="div"]'],
            ['//a/b | //c-d', '//<a>/<b> | //<c-d>'],
            ['//div[div and mod mod 2 = 1]', '//<div>[<div> and <mod> mod 2 = 1]'],
            ['//div[1 * 2]/*', '//<div>[1 * 2]/<*>'],
            ['ancestor::p[text()]', 'ancestor::<p>[text()]'],
            ['attribute::id | @*', 'attribute::{id} | @{*}'],
            ['//svg:path/@xlink:href', '//svg:path/@xlink:href'],
            ['..//a[last() - 1]', '..//<a>[last() - 1]'],
            ['//a[. = \'x and y\'] [@b or not(@c)]', '//<a>[. = \'x and y\'] [@{b} or not(@{c})]'],
            ['$v * 2', '$v * 2'],
        ];
    }

    /** @dataProvider xpaths */
    public function testMapXPath(string $xpath, string $expected): void {
        self::assertSame($expected, self::callPrivate(HtmlDocument::class, 'mapXPath', $xpath, static function(string $name, bool $isAttribute): string {
            return $isAttribute ? '{'.$name.'}' : '<'.$name.'>';
        }));
    }
}
