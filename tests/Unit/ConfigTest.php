<?php

namespace ST_system\Tests\Unit;

use ST_system\Config;
use ST_system\Tests\TestCase;

final class ConfigTest extends TestCase {

    private array $touched = [];

    protected function tearDown(): void {
        foreach ($this->touched as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        Config::reload();

        parent::tearDown();
    }

    private function name(string $base): string {
        return $this->touched[] = 'ST_TEST_'.$base.'_'.strtoupper(bin2hex(random_bytes(3)));
    }

    public function testEnvLookupOrder(): void {
        $name = $this->name('ORDER');

        putenv("{$name}=from-getenv");
        $_ENV[$name]    = 'from-env';
        $_SERVER[$name] = 'from-server';
        $this->assertSame('from-getenv', Config::env($name));

        putenv($name);
        $this->assertSame('from-env', Config::env($name));

        unset($_ENV[$name]);
        $this->assertSame('from-server', Config::env($name));

        unset($_SERVER[$name]);
        $this->assertSame('fallback', Config::env($name, 'fallback'));
    }

    /** Значение не кешируется: изменения окружения видны без reload(). */
    public function testEnvReadsLiveValue(): void {
        $name = $this->name('LIVE');

        $this->assertSame('fallback', Config::env($name, 'fallback'));

        putenv("{$name}=late");
        $this->assertSame('late', Config::env($name, 'fallback'));

        putenv($name);
        $this->assertSame('fallback', Config::env($name, 'fallback'));
    }

    /** В CLI $_SERVER — снимок окружения на старте, putenv() его не обновляет. */
    public function testPutenvOverridesStaleServerSnapshot(): void {
        $name = $this->name('STALE');

        $_SERVER[$name] = 'stale';
        putenv("{$name}=fresh");

        $this->assertSame('fresh', Config::env($name));
    }

    public function testComposerRootIsDetected(): void {
        $root = Config::env('COMPOSER_ROOT');

        $this->assertFileExists($root.'/composer.json');
        $this->assertSame(realpath(dirname(__DIR__, 2)), realpath($root));
    }

    public function testIni(): void {
        $this->assertSame((string)ini_get('memory_limit'), Config::ini('memory_limit'));
        $this->assertSame('dflt', Config::ini('no.such.ini.key', 'dflt'));
    }

    public function testRuntimeConfigAndImmutableFill(): void {
        Config::setConfig('tests.runtime.value', 1);
        $this->assertSame(1, Config::config('tests.runtime.value'));
        $this->assertSame(['value' => 1], Config::config('tests.runtime'));
        $this->assertSame('d', Config::config('tests.runtime.missing', 'd'));

        Config::fillConfig('tests.fill', ['a' => 1, 'b' => ['c' => 2]]);
        Config::fillConfig('tests.fill', ['a' => 9, 'd' => 3]);
        $this->assertSame(['a' => 1, 'b' => ['c' => 2], 'd' => 3], Config::config('tests.fill'));

        Config::setImmutableConfig('TestsImmutable', 'x', 1);
        Config::fillImmutableConfig('TestsImmutable', '', ['x' => 9, 'y' => 2]);
        $this->assertSame(['x' => 1, 'y' => 2], Config::getImmutableConfig('TestsImmutable'));
        $this->assertSame(2, Config::getImmutableConfig('TestsImmutable', 'y'));
        $this->assertNull(Config::getImmutableConfig('TestsImmutable', 'z'));
    }

    /**
     * init() разрешён один раз на процесс.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitLoadsDotenvAndConfigDirectory(): void {
        $dir = $this->tmpDir('config');

        $this->writeFile("{$dir}/.env", implode("\n", [
            "\xEF\xBB\xBF# comment",
            'PLAIN=value',
            'export EXPORTED=yes',
            'SPACED = trimmed   # inline comment',
            'HASH=a#b',
            'EMPTY=',
            'SINGLE=\'raw $PLAIN \n\'',
            'DOUBLE="esc\tq\" $PLAIN ${EXPORTED}"',
            'MULTI="line1',
            'line2"',
            'REF=$PLAIN-suffix',
            'PRESET=from-file',
            '1INVALID=x',
            'no equals sign',
        ])."\r\n");

        $this->writeFile("{$dir}/app.php", '<?php return ["name" => "php-config", "nested" => ["k" => 1]];');
        $this->writeFile("{$dir}/db.json", '{"host": "localhost", "port": 5432}');
        $this->writeFile("{$dir}/mail", "# ini-like\nFROM = \"robot@example.com\"\nRETRIES=3\n");

        $_SERVER['PRESET'] = 'from-server';

        Config::init(['config_path' => $dir]);

        $this->assertSame('value', $_ENV['PLAIN']);
        $this->assertSame('value', getenv('PLAIN'));
        $this->assertSame('yes', Config::env('EXPORTED'));
        $this->assertSame('trimmed', Config::env('SPACED'));
        $this->assertSame('a#b', Config::env('HASH'));
        $this->assertSame('', Config::env('EMPTY', 'dflt'));
        $this->assertSame('raw $PLAIN \n', Config::env('SINGLE'));
        $this->assertSame("esc\tq\" value yes", Config::env('DOUBLE'));
        $this->assertSame("line1\nline2", Config::env('MULTI'));
        $this->assertSame('value-suffix', Config::env('REF'));
        $this->assertSame('from-server', Config::env('PRESET'));
        $this->assertArrayNotHasKey('1INVALID', $_ENV);

        $this->assertSame('php-config', Config::config('app.name'));
        $this->assertSame(1, Config::config('app.nested.k'));
        $this->assertSame(5432, Config::config('db.port'));
        $this->assertSame('robot@example.com', Config::config('mail.FROM'));
        $this->assertSame('3', Config::config('mail.RETRIES'));
        $this->assertNull(Config::config('missing.key'));

        $this->expectException(\LogicException::class);
        Config::init();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNamespacedKeyIsNestedDirectory(): void {
        $dir = $this->tmpDir('config');
        $this->writeFile("{$dir}/ST_system/View.php", '<?php return ["cache" => ["use" => true]];');

        Config::init(['config_path' => $dir, 'dotenv_path' => $this->tmpDir('noenv')]);

        $this->assertTrue(Config::config('ST_system\View.cache.use'));
    }

    /**
     * Ключ X собирается из каталога X/ и файла X.php поверх него.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testKeyMergesItsDirectoryAndFile(): void {
        $dir = $this->tmpDir('config');
        $this->writeFile("{$dir}/policy/tools.php", '<?php return ["*" => "R", "shell" => "X"];');
        $this->writeFile("{$dir}/policy.php", '<?php return ["tools" => ["shell" => ""], "ask" => ["shell"]];');

        Config::init(['config_path' => $dir, 'dotenv_path' => $this->tmpDir('noenv')]);

        $this->assertSame('R', Config::config('policy.tools.*'));
        $this->assertSame('', Config::config('policy.tools.shell'));
        $this->assertSame(['shell'], Config::config('policy.ask'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitWithSingleConfigFile(): void {
        $file = $this->writeFile($this->tmpDir('config').'/settings.json', '{"a": {"b": 1}, "c": 2}');

        Config::init(['config_path' => $file, 'dotenv_path' => $this->tmpDir('noenv')]);

        $this->assertSame(1, Config::config('a.b'));
        $this->assertSame(2, Config::config('c'));
    }

    /**
     * Относительный путь - от каталога файла, вызвавшего init(), а не от рабочего каталога.
     *
     * @dataProvider initPaths
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitResolvesPathsFromCallingFile(string $params, string $value, string $env): void {
        $root = $this->tmpDir('site');
        $this->writeFile("{$root}/config/app.php", '<?php return ["name" => "site"];');
        $this->writeFile("{$root}/config/.env", "ST_INIT=site\n");
        $this->writeFile("{$root}/theme/config/app.php", '<?php return ["name" => "theme"];');
        $this->writeFile("{$root}/theme/config/.env", "ST_INIT=theme\n");
        $this->writeFile("{$root}/theme/env/.env", "ST_INIT=env\n");
        // Рабочий каталог с тем же config/: взятый из него конфиг виден по значению.
        $this->writeFile("{$root}/cwd/config/app.php", '<?php return ["name" => "cwd"];');
        $this->writeFile("{$root}/cwd/config/.env", "ST_INIT=cwd\n");
        $file = $this->writeFile("{$root}/theme/functions.php", "<?php \\ST_system\\Config::init({$params});");

        $_SERVER['DOCUMENT_ROOT'] = $root;
        putenv("DOCUMENT_ROOT={$root}");
        chdir("{$root}/cwd");
        require $file;

        $this->assertSame($value, Config::config('app.name', Config::config('name', 'none')));
        $this->assertSame($env, Config::env('ST_INIT', 'none'));
    }

    public static function initPaths(): array {
        return [
            './config'      => ['["config_path" => "./config"]', 'theme', 'theme'],
            'config'        => ['["config_path" => "config"]', 'theme', 'theme'],
            '../config'     => ['["config_path" => "../config"]', 'site', 'site'],
            '~/config'      => ['["config_path" => "~/config"]', 'site', 'site'],
            'полный'        => ['["config_path" => dirname(__DIR__)."/config"]', 'site', 'site'],
            'файл'          => ['["config_path" => "./config/app.php"]', 'theme', 'theme'],
            'dotenv_path'   => ['["config_path" => "config", "dotenv_path" => "./env"]', 'theme', 'env'],
            'dotenv_path ~' => ['["config_path" => "config", "dotenv_path" => "~/config"]', 'theme', 'site'],
            'пустой'        => ['["config_path" => "", "dotenv_path" => "env"]', 'none', 'env'],
        ];
    }

    /** Полный путь не меняется, в том числе с буквой диска и схемой потока. */
    public function testFullPathsStayAsGiven(): void {
        $resolve = \Closure::bind(static function (string $path): string {
            return Config::resolvePath($path);
        }, null, Config::class);

        foreach (['', '/srv/site/../config/', 'C:\\site\\config', 'C:/site/config', '\\\\server\\share\\config', 'phar:///srv/app.phar/config'] as $path)
            $this->assertSame($path, $resolve($path));
    }
}
