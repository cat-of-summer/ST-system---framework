<?php

namespace ST_system\Tests\Unit\DOM;

/** @requires PHP >= 8.4 */
final class Html5DriverTest extends HtmlDriverTestCase {

    protected function driver(): string {
        return 'html5';
    }

    public function testTableTemplates(): void {
        $html = '<template><tr><td><img src="a.png"></td></tr></template><template><i></i><template><b></b></template></template>';
        $doc  = $this->doc($html);

        self::assertCount(1, $doc->query('//tr//img'));
        self::assertSame($html, $doc->html());

        $doc->replaceWithComment($doc->query('//b')[0], 'B');
        self::assertSame(str_replace('<b></b>', '<!--B-->', $html), $doc->html());
    }
}
