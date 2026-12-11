<?php

namespace ST_system\Tests\Unit\Storage;

use ST_system\Storage\Mimes\CssMime;
use ST_system\Tests\TestCase;

final class CssMimeTest extends TestCase {

    /** @dataProvider minifyCases */
    public function testMinify(string $css, string $expected): void {
        $this->assertSame($expected, CssMime::__minify($css, []));
    }

    public function minifyCases(): array {
        return [
            'whitespace and last semicolon' => [
                ".a {\n  color : red ;\n  margin: 0 auto ;\n}\n",
                '.a{color:red;margin:0 auto}',
            ],
            'comments' => [
                "/* header ' */ .x{color:red;} /* tail */",
                '.x{color:red}',
            ],
            'combinators' => [
                '.b > .c ~ .d + .e , .f { top: -1px }',
                '.b>.c~.d+.e,.f{top:-1px}',
            ],
            'descendant pseudo-class keeps its space' => [
                '.a :hover , .b:hover { color: red !important }',
                '.a :hover,.b:hover{color:red !important}',
            ],
            'calc keeps operator spacing' => [
                '.a { width: calc(100% - 2px); height: calc( 1px + 2em ) }',
                '.a{width:calc(100% - 2px);height:calc(1px + 2em)}',
            ],
            'strings are untouched' => [
                '.a::before { content: "a , b ; c /* x */"; quotes: \'«\' \'»\' }',
                '.a::before{content:"a , b ; c /* x */";quotes:\'«\' \'»\'}',
            ],
            'urls' => [
                '.bg { background: url( \'a b.png\' ) no-repeat, url( img/x.png ) }',
                '.bg{background:url(\'a b.png\') no-repeat,url(img/x.png)}',
            ],
            'data uri with semicolons' => [
                '@font-face { src: url(data:font/woff2;base64,AA==) format("woff2") }',
                '@font-face{src:url(data:font/woff2;base64,AA==) format("woff2")}',
            ],
            'media query' => [
                '@media screen and (max-width: 600px) { .a { top: 0 } }',
                '@media screen and (max-width:600px){.a{top:0}}',
            ],
            'nth-child and shorthand slashes' => [
                'li:nth-child( 2n + 1 ) { font: 12px/1.5 "Open Sans", sans-serif; grid-area: 1 / 2 }',
                'li:nth-child(2n+1){font:12px/1.5 "Open Sans",sans-serif;grid-area:1 / 2}',
            ],
        ];
    }

    public function testLinksFromUrlAndImport(): void {
        $css = <<<'CSS'
@import "reset.css";
@import url('fonts/fonts.css');
/* .old { background: url(old.png) } */
.a { background: url(../img/a.png) no-repeat, url( "img/b.svg#icon" ) }
@font-face { src: url(data:font/woff2;base64,AA==) format("woff2"), url('//cdn.example.net/f.woff2') }
.b { background: url(../img/a.png) }
.c { background: url() }
CSS;

        $links = \ST_system\Storage\Resource::make(['body' => $css, 'mime' => 'text/css'])->links('https://shop.example.sk/css/site.css');

        $this->assertSame([
            'https://shop.example.sk/css/fonts/fonts.css',
            'https://shop.example.sk/img/a.png',
            'https://shop.example.sk/css/img/b.svg#icon',
            'https://cdn.example.net/f.woff2',
            'https://shop.example.sk/css/reset.css',
        ], array_column($links, 'url'));
        $this->assertSame(['url', 'url', 'url', 'url', 'import'], array_column($links, 'attr'));
        $this->assertSame('../img/a.png', $links[1]['raw']);
        $this->assertSame(['asset'], array_values(array_unique(array_column($links, 'kind'))));
    }

    public function testMinifiedFileIsCachedByMtime(): void {
        $dir  = $this->tmpDir('css');
        $file = $this->writeFile("{$dir}/style.css", ".a { color : red ; }");

        $min = \ST_system\Storage\File::make($file)->minify();

        $this->assertSame('.a{color:red}', $min->getRaw());
        $this->assertStringEndsWith('style.min.css', $min->getPathname());

        $this->writeFile($file, '.b { top : 0 }');
        touch($file, time() + 5);
        clearstatcache();

        $this->assertSame('.b{top:0}', \ST_system\Storage\File::make($file)->minify()->getRaw());
    }
}
