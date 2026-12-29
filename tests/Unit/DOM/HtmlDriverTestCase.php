<?php

namespace ST_system\Tests\Unit\DOM;

use ST_system\DOM\HtmlDocument;
use ST_system\Tests\TestCase;

/** Общие проверки драйверов: одна разметка и одни правила дают один результат. */
abstract class HtmlDriverTestCase extends TestCase {

    protected const PAGE = <<<'HTML'
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Магазин &amp; склад</title>
<link rel="shortcut icon" href="/favicon.png">
<link rel="stylesheet" href="/site.css">
<style>.a > .b { content: "\201C</b>" }</style>
<script>var tpl = '<div class="x"></div>'; if (a && b < c) alert("Привет");</script>
</head>
<body>
<!-- Комментарий: <div class="x"> && -->
<div class="x"><img src="/i/фото 1.png" alt="Фото"></div>
<st-card @click="open(1 > 0)" #model="item.name" :key="id"><b #if="a && b">Текст</b></st-card>
<svg viewBox="0 0 24 24" aria-hidden="true"><linearGradient id="g"></linearGradient><path d="M0 0"/></svg>
<p>Цена: 5 &lt; 6, «кавычки» 😀</p>
<textarea><div class="x">не узел</div></textarea>
<template><li class="tpl" @click="go()"><img src="/t.png"></li></template>
</body>
</html>
HTML;

    abstract protected function driver(): string;

    protected function doc(string $html): HtmlDocument {
        return HtmlDocument::make($html, ['driver' => $this->driver()]);
    }

    /** @return string[] HTML выбранных узлов */
    protected function find(string $html, string $xpath): array {
        $doc = $this->doc($html);

        return array_map([$doc, 'outerHtml'], $doc->query($xpath));
    }

    public function testKeepsMarkup(): void {
        $html = $this->doc(self::PAGE)->html();

        foreach ([
            '<!DOCTYPE html>', '<html lang="ru">', 'Магазин &amp; склад',
            '.a > .b { content: "\201C</b>" }',
            'var tpl = \'<div class="x"></div>\'; if (a && b < c) alert("Привет");',
            '<!-- Комментарий: <div class="x"> && -->',
            '/i/фото 1.png', '@click="open(1 > 0)"', '#model="item.name"', ':key="id"', '<b #if="a &',
            'viewBox="0 0 24 24"', '<linearGradient id="g">', '5 &lt; 6, «кавычки» 😀',
            '<template><li class="tpl" @click="go()"><img src="/t.png"></li></template>',
        ] as $part)
            self::assertStringContainsString($part, $html);

        self::assertStringNotContainsString('&#', $html);
        self::assertStringNotContainsString('data-st-node', $html);
        self::assertStringEndsWith('</html>', trim($html));
    }

    public function testSecondPassChangesNothing(): void {
        $once = $this->doc(self::PAGE)->html();

        self::assertSame($once, $this->doc($once)->html());
    }

    public function rules(): array {
        return [
            ['//head', 1], ['/html/head/link', 2], ['//head/link[contains(@rel,"icon")]', 1],
            ['//div[@class="x"]', 1], ["//div[@class='x']/img[1]", 1], ['//svg', 1], ['//svg/path', 1],
            ['//svg[@viewBox="0 0 24 24"]', 1], ['//linearGradient', 1], ['//*[@lang]', 1],
            ['//body/*[self::div or self::p]', 2], ['//div | //svg', 2], ['//p[not(@*)]', 1],
            ['//li[@class="tpl"]//img', 1], ['//template/li', 1], ['//st-card/b', 1],
            ['//p[contains(., "«кавычки»")]', 1], ['//script[contains(., "Привет")]', 1],
            ['//textarea/div', 0], ['//img/ancestor::div', 1], ['//link[position() = 2 and @href]', 1],
            ['//comment()', 1], ['//section', 0], ['count(//div)', 0],
        ];
    }

    /** @dataProvider rules */
    public function testXPath(string $xpath, int $count): void {
        self::assertCount($count, $this->doc(self::PAGE)->query($xpath));
    }

    public function testValidXPath(): void {
        $config = ['driver' => $this->driver()];

        foreach (['//head', '//div[@class="x"]', 'count(//a)', '//a/@href'] as $xpath)
            self::assertTrue(HtmlDocument::validXPath($xpath, $config), $xpath);

        foreach (['', '//*[', '//div[@class="x]', 'foo:bar', 'nofunc(1)'] as $xpath)
            self::assertFalse(HtmlDocument::validXPath($xpath, $config), $xpath);
    }

    public function testInvalidXPathThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->doc(self::PAGE)->query('//*[');
    }

    public function testReplaceAndRestore(): void {
        $before = $this->doc(self::PAGE)->html();

        foreach (['//head/link[contains(@rel,"icon")]', '//head', '//st-card', '//svg', '//li/img', '//template', '//script', '//p/text()'] as $xpath) {
            $doc  = $this->doc(self::PAGE);
            $node = $doc->query($xpath)[0];
            $html = $doc->outerHtml($node);

            self::assertTrue($doc->replaceWithComment($node, 'CHUNK'), $xpath);

            $cut = $doc->html();
            self::assertStringNotContainsString($html, $cut, $xpath);
            self::assertSame(1, substr_count($cut, '<!--CHUNK-->'), $xpath);
            self::assertSame($before, str_replace('<!--CHUNK-->', $html, $cut), $xpath);
        }
    }

    public function testOuterHtmlSeesReplacedChildren(): void {
        $doc = $this->doc(self::PAGE);
        $doc->replaceWithComment($doc->query('//li/img')[0], 'A');

        self::assertSame('<template><li class="tpl" @click="go()"><!--A--></li></template>', $doc->outerHtml($doc->query('//template')[0]));
    }

    public function testReplaceOnlyAttachedNodes(): void {
        $doc = $this->doc('<div><div><i></i></div></div>');
        [$outer, $inner] = $doc->query('//div');

        self::assertTrue($doc->replaceWithComment($outer, 'A'));
        self::assertFalse($doc->replaceWithComment($inner, 'B'));
        self::assertFalse($doc->replaceWithComment($outer, 'C'));
        self::assertSame('<!--A-->', $doc->html());

        $doc = $this->doc('<a href="x">1</a>');
        self::assertFalse($doc->replaceWithComment($doc->query('//a/@href')[0], 'A'));
        self::assertFalse($doc->replaceWithComment($doc->getDom(), 'A'));
    }

    public function testFragment(): void {
        $html = "  <link rel=\"icon\">текст <p @click=\"a\">один</p>\n<p>два</p>";
        $doc  = $this->doc($html);

        self::assertSame($html, $doc->html());
        self::assertSame([], $doc->query('//html | //head | //body'));
        self::assertCount(3, $doc->query('//*'));
        self::assertSame('', $this->doc('')->html());
        self::assertSame('просто текст', $this->doc('просто текст')->html());
    }

    public function testFragmentWithPageInScriptIsFragment(): void {
        $html = '<script>w.write("<html><body></body></html>")</script><p>a</p>';

        self::assertSame($html, $this->doc($html)->html());
    }

    public function testLegacyDoctypeIsKept(): void {
        $doctype = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">';

        self::assertStringStartsWith($doctype."\n<html>", $this->doc($doctype."\n<html><head></head><body></body></html>")->html());
        self::assertStringStartsWith('<html>', $this->doc('<html><body>a</body></html>')->html());
    }

    public function testNoscriptInHeadKeepsHead(): void {
        $noscript = '<noscript><img src="https://t.example/p.gif?a=1&b=2" height="1"></noscript>';
        $doc      = $this->doc('<!DOCTYPE html><html><head>'.$noscript.'<link rel="icon" href="/f.ico"></head><body><p>a</p></body></html>');

        self::assertCount(1, $doc->query('//head/link[contains(@rel,"icon")]'));
        self::assertSame($noscript, $doc->outerHtml($doc->query('//head/noscript')[0]));
        self::assertStringContainsString($noscript.'<link', $doc->html());
        self::assertStringContainsString('<body><p>a</p></body>', $doc->html());
    }

    public function testBrokenInput(): void {
        self::assertStringContainsString('<p>до ? после</p>', $this->doc("<html><body><p>до \xD0 после</p></body></html>")->html());
        self::assertStringStartsWith('<!DOCTYPE html>', $this->doc("\xEF\xBB\xBF<!DOCTYPE html><html><body></body></html>")->html());

        // Вывод после </html> и незакрытые теги.
        $html = $this->doc('<!DOCTYPE html><html><head></head><body><ul><li>1<li>2</ul></body></html><div>хвост</div>')->html();
        self::assertStringContainsString('<div>хвост</div>', $html);
        self::assertStringEndsWith('</body></html>', $html);
    }

    public function testOutputBeforePage(): void {
        $html = $this->doc('<b>Warning</b>: x<!DOCTYPE html><html lang="sk"><head><title>q</title></head><body><p>1</p></body></html>')->html();

        self::assertStringContainsString('<html lang="sk">', $html);
        self::assertStringContainsString('<b>Warning</b>', $html);
        self::assertStringContainsString('<p>1</p>', $html);
    }

    public function testNamesWithColon(): void {
        self::assertSame('<p><o:p>a</o:p></p>', $this->doc('<p><o:p>a</o:p></p>')->html());
    }

    public function testVoidElements(): void {
        $html = '<video><source src="a.mp4"><source src="b.mp4"><track src="c.vtt"></video><picture><source srcset="a.webp"><img src="a.png"></picture>x<br>y<wbr>z';

        self::assertSame($html, $this->doc($html)->html());
        self::assertSame(['<img src="a.png">'], $this->find($html, '//picture/img'));
        self::assertSame(['<source src="a.mp4">'], $this->find($html, '//video/source[1]'));
    }

    public function testEntities(): void {
        $html = $this->doc('<p title="&laquo;a&raquo;">&copy;&nbsp;&starf; &amp;#1040; &copy 5 &lt; 6 &amp;lt; &unknown; A&B</p>')->html();

        self::assertStringContainsString('★ &amp;#1040; © 5 &lt; 6 &amp;lt; &amp;unknown; A&amp;B', $html);
        self::assertCount(1, $this->find('<p title="&laquo;a&raquo;">1</p>', '//p[@title="«a»"]'));
    }
}
