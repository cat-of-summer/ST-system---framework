<?php

namespace ST_system\Tests\Unit\API\Geo;

use ST_system\API\Drivers\Geo\SxGeo;
use ST_system\Tests\TestCase;

/** update(): база - в db_path, рабочий файл заменяется только проверенной. Архив - с локального сервера PHP. */
final class SxGeoUpdateTest extends TestCase {

    /** @var resource|null */
    private $server = null;
    private string $url = '';
    private string $web = '';
    private array $config = [];

    protected function setUp(): void {
        parent::setUp();
        if (!class_exists(\ZipArchive::class) || !function_exists('curl_init')) $this->markTestSkipped('нужны zip и curl');

        $this->config = ['db_path' => SxGeo::config('db_path'), 'db_url' => SxGeo::config('db_url'), 'mode' => SxGeo::config('mode')];
        $this->web    = $this->tmpDir('web');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->url    = "http://127.0.0.1:{$port}/base.zip";
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $this->web], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    }

    protected function tearDown(): void {
        if (is_resource($this->server)) { proc_terminate($this->server); proc_close($this->server); }
        if ($this->config) SxGeo::setConfig($this->config);
        parent::tearDown();
    }

    private function publish(string $content): void {
        $zip = new \ZipArchive();
        $zip->open($this->web.'/base.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('SxGeoCountry.dat', $content);
        $zip->close();
    }

    private static function base(): string {
        return (string)file_get_contents(dirname(__DIR__, 4).'/assets/geo/SxGeo.dat');
    }

    public function testDownloadsToConfiguredPath(): void {
        $path = $this->tmpDir('geo').'/nested/SxGeo.dat';
        SxGeo::setConfig(['db_path' => $path, 'db_url' => $this->url, 'mode' => 'local']);
        $this->publish(self::base());

        $driver = SxGeo::create('');
        self::assertSame([], $driver->getDetails('77.88.55.60'));
        self::assertTrue($driver->update());
        self::assertFileExists($path);
        self::assertSame('RU', $driver->getDetails('77.88.55.60')['country_code'] ?? null);
        self::assertNotNull($driver->version());
        self::assertSame(['SxGeo.dat'], array_values(array_diff(scandir(dirname($path)), ['.', '..'])), 'временный каталог убран');
    }

    public function testBrokenDownloadKeepsWorkingBase(): void {
        $path = $this->writeFile($this->tmpDir('geo').'/SxGeo.dat', self::base());
        SxGeo::setConfig(['db_path' => $path, 'db_url' => $this->url, 'mode' => 'local']);

        foreach (['не база', substr(self::base(), 0, 400000)] as $broken) {
            $this->publish($broken);
            self::assertFalse(SxGeo::create('')->update());
            self::assertSame(md5(self::base()), md5_file($path));
        }
    }
}
