<?php

namespace ST_system\Tests\Unit;

use ST_system\Assets;
use ST_system\Cache\CacheManager;
use ST_system\Storage\File;
use ST_system\Tests\TestCase;

/** @requires extension gd */
final class AssetsManifestTest extends TestCase {

    /** @return array{0: array, 1: string} манифест и теги */
    private function manifest(array $params): array {
        $dir = $this->tmpDir('manifest');

        $image = imagecreatetruecolor(64, 64);
        imagepng($image, $dir.'/icon.png');

        $cache = CacheManager::make(['manifest', $dir], ['driver' => 'filesystem', 'dir' => $dir.'/cache', 'ttl' => -1]);
        $html  = self::callPrivate(Assets::class, 'generateManifest', File::make($dir.'/icon.png'), $params, $cache);

        $files = iterator_to_array(new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)),
            '/site\.webmanifest$/'
        ), false);
        self::assertCount(1, $files);

        return [json_decode(file_get_contents((string)$files[0]), true), $html];
    }

    public function testExtraMembersReachManifest(): void {
        $extra = [
            'id' => '/', 'scope' => '/shop/', 'lang' => 'ru', 'description' => 'Описание',
            'shortcuts' => [['name' => 'Каталог', 'url' => '/catalog/']],
        ];

        [$manifest, $html] = $this->manifest(['name' => 'Сайт', 'start_url' => '/shop/', 'icons' => 'чужое'] + $extra);

        foreach ($extra as $key => $value) self::assertSame($value, $manifest[$key]);
        self::assertSame('/shop/', $manifest['start_url']);
        self::assertSame('Сайт', $manifest['short_name']);
        self::assertSame(['192x192', '512x512'], array_column($manifest['icons'], 'sizes'));
        self::assertStringContainsString('rel="manifest"', $html);
    }

    public function testDefaults(): void {
        [$manifest] = $this->manifest(['name' => 'Сайт']);

        self::assertSame('/', $manifest['start_url']);
        self::assertSame('standalone', $manifest['display']);
        self::assertArrayNotHasKey('scope', $manifest);
    }
}
