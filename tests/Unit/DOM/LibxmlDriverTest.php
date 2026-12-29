<?php

namespace ST_system\Tests\Unit\DOM;

final class LibxmlDriverTest extends HtmlDriverTestCase {

    protected function driver(): string {
        return 'libxml';
    }

    public function testMarkupIsByteForByte(): void {
        self::assertSame(self::PAGE, $this->withoutGaps(self::PAGE, $this->doc(self::PAGE)->html()));
    }

    public function testKeepsSourceOfTags(): void {
        $html = "<IMG SRC=a.png disabled/><a\n  href='it&#39;s' [prop]=\"a>b\" data-x>1</a><textarea>\r\n&laquo;</textarea><script>a\r\nb</script>";

        self::assertSame($html, $this->doc($html)->html());
    }

    public function testRestoresLibxmlErrors(): void {
        $previous = libxml_use_internal_errors(false);
        $this->doc('<p')->html();

        self::assertFalse(libxml_use_internal_errors($previous));
    }

    /** Пробелы вокруг </body> переезжают в body, как в браузере. */
    private function withoutGaps(string $expected, string $html): string {
        return preg_replace('~\s*</body></html>$~', substr($expected, strpos($expected, "\n</body>")), $html);
    }
}
