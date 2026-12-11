<?php

namespace ST_system\Tests\Unit\Storage;

use ST_system\Storage\Mimes\HtmlMime;
use ST_system\Storage\Resource;
use ST_system\Tests\TestCase;

final class HtmlMimeTest extends TestCase {

    private const PAGE = <<<'HTML'
<!doctype html>
<html><head>
<link rel="stylesheet" href="/css/site.css?v=2">
<link rel="icon" href="favicon.ico">
<link rel="canonical" href="https://shop.example.sk/catalog/">
<meta property="og:image" content="https://cdn.example.net/og.jpg">
<script src="//cdn.example.net/app.js"></script>
<style>.hero { background: url('img/hero.jpg') } @import "print.css";</style>
</head><body>
<a href="product?id=5&amp;utm_source=x#reviews">Товар</a>
<a href="../about">О нас</a>
<a href="#top">Наверх</a>
<a href="mailto:info@example.sk">Почта</a>
<a href="tel:+421900123456">Телефон</a>
<a href="javascript:void(0)">JS</a>
<img src="data:image/png;base64,AA==" alt="">
<img src="img/a.jpg" srcset="img/a-480.jpg 480w, img/a-800.jpg 800w">
<picture><source srcset="img/b.webp 1x,img/b@2x.webp 2x"></picture>
<video poster="img/poster.jpg"><source src="video/intro.mp4"></video>
<div class="t-bgimg" data-original="https://static.tildacdn.com/tild1/cover.jpg"></div>
<div class="t-cover__carrier" data-content-cover-bg="https://static.tildacdn.com/tild2/bg.jpg"></div>
<div style="background-image: url(&quot;img/c.png&quot;)"></div>
<a href="img/a.jpg">Картинка ссылкой</a>
<iframe src="/widget"></iframe>
</body></html>
HTML;

    private static function resource(string $html): Resource {
        return Resource::make(['body' => $html, 'mime' => 'text/html']);
    }

    public function testLinksAreResolvedAgainstPage(): void {
        $links = self::resource(self::PAGE)->links('https://shop.example.sk/catalog/item/');
        $urls  = array_map(fn($l) => $l['kind'].' '.$l['url'], $links);

        $expected = [
            'asset https://shop.example.sk/css/site.css?v=2',
            'asset https://shop.example.sk/catalog/item/favicon.ico',
            'page https://shop.example.sk/catalog/',
            'asset https://cdn.example.net/og.jpg',
            'asset https://cdn.example.net/app.js',
            'page https://shop.example.sk/catalog/item/product?id=5&utm_source=x#reviews',
            'page https://shop.example.sk/catalog/about',
            'asset https://shop.example.sk/catalog/item/img/a.jpg',
            'asset https://shop.example.sk/catalog/item/img/a-480.jpg',
            'asset https://shop.example.sk/catalog/item/img/a-800.jpg',
            'asset https://shop.example.sk/catalog/item/img/b.webp',
            'asset https://shop.example.sk/catalog/item/img/b@2x.webp',
            'asset https://shop.example.sk/catalog/item/img/poster.jpg',
            'asset https://shop.example.sk/catalog/item/video/intro.mp4',
            'asset https://shop.example.sk/catalog/item/img/c.png',
            'page https://shop.example.sk/catalog/item/img/a.jpg',
            'page https://shop.example.sk/widget',
            'asset https://static.tildacdn.com/tild1/cover.jpg',
            'asset https://static.tildacdn.com/tild2/bg.jpg',
            'asset https://shop.example.sk/catalog/item/img/hero.jpg',
            'asset https://shop.example.sk/catalog/item/print.css',
        ];

        $this->assertSame($expected, $urls);
    }

    public function testRawValuesAndPlacesAreKept(): void {
        $links = self::resource(self::PAGE)->links('https://shop.example.sk/');
        $byUrl = array_column($links, null, 'url');

        $this->assertSame('/css/site.css?v=2', $byUrl['https://shop.example.sk/css/site.css?v=2']['raw']);
        $this->assertSame(['link', 'href'], [$byUrl['https://shop.example.sk/css/site.css?v=2']['tag'], $byUrl['https://shop.example.sk/css/site.css?v=2']['attr']]);
        $this->assertSame('srcset', $byUrl['https://shop.example.sk/img/a-800.jpg']['attr']);
        $this->assertSame('data-content-cover-bg', $byUrl['https://static.tildacdn.com/tild2/bg.jpg']['attr']);
        $this->assertSame('style', $byUrl['https://shop.example.sk/img/c.png']['attr']);
    }

    public function testWithoutBaseValuesAreAsInMarkup(): void {
        $links = self::resource('<a href="a/b">x</a><img src="/i.png"><a href="#x">y</a>')->links();

        $this->assertSame(['a/b', '/i.png'], array_column($links, 'url'));
    }

    public function testBaseHrefWins(): void {
        $html  = '<html><head><base href="https://cdn.example.net/site/"></head><body><img src="logo.png"></body></html>';
        $links = self::resource($html)->links('https://shop.example.sk/page');

        $this->assertSame(['https://cdn.example.net/site/logo.png'], array_column($links, 'url'));
    }

    /** @dataProvider resolveCases */
    public function testResolveUrl(string $base, string $ref, string $expected): void {
        $this->assertSame($expected, HtmlMime::resolveUrl($base, $ref));
    }

    public function resolveCases(): array {
        // RFC 3986, 5.4.1 и пограничные случаи
        $base = 'http://a/b/c/d;p?q';

        return [
            'g'           => [$base, 'g', 'http://a/b/c/g'],
            './g'         => [$base, './g', 'http://a/b/c/g'],
            'g/'          => [$base, 'g/', 'http://a/b/c/g/'],
            '/g'          => [$base, '/g', 'http://a/g'],
            '//g'         => [$base, '//g', 'http://g'],
            '?y'          => [$base, '?y', 'http://a/b/c/d;p?y'],
            'g?y'         => [$base, 'g?y', 'http://a/b/c/g?y'],
            '#s'          => [$base, '#s', 'http://a/b/c/d;p?q#s'],
            'empty'       => [$base, '', 'http://a/b/c/d;p?q'],
            '.'           => [$base, '.', 'http://a/b/c/'],
            '..'          => [$base, '..', 'http://a/b/'],
            '../g'        => [$base, '../g', 'http://a/b/g'],
            '../../g'     => [$base, '../../g', 'http://a/g'],
            '../../../g'  => [$base, '../../../g', 'http://a/g'],
            'absolute'    => [$base, 'HTTPS://Example.com/x/../y', 'https://Example.com/y'],
            'port'        => ['http://127.0.0.1:8080/a/b', 'c', 'http://127.0.0.1:8080/a/c'],
            'host only'   => ['https://shop.example.sk', 'catalog', 'https://shop.example.sk/catalog'],
            'mailto kept' => [$base, 'mailto:x@example.sk', 'mailto:x@example.sk'],
            'no base'     => ['', 'g', 'g'],
        ];
    }
}
