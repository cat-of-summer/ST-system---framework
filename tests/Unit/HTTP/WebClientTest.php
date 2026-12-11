<?php

namespace ST_system\Tests\Unit\HTTP;

use ST_system\HTTP\WebClient;
use ST_system\Tests\Support\StubServer;
use ST_system\Tests\TestCase;

final class WebClientTest extends TestCase {

    public function testSinkWritesBodyToFile(): void {
        $file = $this->tmpDir('sink').'/nested/body.txt';

        $result = WebClient::create(StubServer::url().'/text', ['sink' => $file])->send()[0];

        $this->assertSame(200, $result['status']);
        $this->assertNull($result['body'], 'тело в памяти не держится');
        $this->assertNull($result['data']);
        $this->assertSame($file, $result['file']);
        $this->assertSame(10, $result['size']);
        $this->assertFalse($result['exceeded']);
        $this->assertSame('plain text', file_get_contents($file));
    }

    public function testSinkKeepsOnlyBodyAfterRedirect(): void {
        $file = $this->tmpDir('sink').'/body.txt';

        $result = WebClient::create(StubServer::url().'/redirect-text', ['sink' => $file])->send()[0];

        $this->assertSame(200, $result['status']);
        $this->assertSame('plain text', file_get_contents($file));
    }

    public function testEmptyBodyGivesEmptyFile(): void {
        $file = $this->tmpDir('sink').'/empty.txt';

        $result = WebClient::create(StubServer::url().'/empty', ['sink' => $file])->send()[0];

        $this->assertSame(204, $result['status']);
        $this->assertSame($file, $result['file']);
        $this->assertSame('', file_get_contents($file));
    }

    public function testSinkLimitAbortsAndRemovesFile(): void {
        $file = $this->tmpDir('sink').'/big.txt';

        $result = WebClient::create(StubServer::url().'/text', ['sink' => $file, 'sink_limit' => 5, 'exception' => false])->send()[0];

        $this->assertTrue($result['exceeded']);
        $this->assertNull($result['file']);
        $this->assertSame(23, $result['errno']);
        $this->assertStringContainsString('sink_limit', $result['error']);
        $this->assertFileDoesNotExist($file);
    }

    public function testSinkLimitThrowsWithException(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sink_limit');

        WebClient::create(StubServer::url().'/text', ['sink' => $this->tmpDir('sink').'/big.txt', 'sink_limit' => 5])->send();
    }

    public function testSinkPerRequestFromPrepareEvent(): void {
        $dir = $this->tmpDir('sink');

        $client = WebClient::create(StubServer::url().'/{p}/text')->query(['p' => ['a', 'b']]);
        $client->on('prepare', function (array &$spec) use ($dir) {
            $spec['sink'] = $dir.'/'.basename(dirname($spec['url'])).'.txt';
        });
        $results = $client->send();

        $this->assertCount(2, $results);
        $this->assertSame('plain text', file_get_contents($dir.'/a.txt'));
        $this->assertSame('plain text', file_get_contents($dir.'/b.txt'));
    }

    public function testResolveConnectsToGivenAddressWithHostName(): void {
        $port = parse_url(StubServer::url(), PHP_URL_PORT);

        $result = WebClient::create("http://site.invalid:{$port}/echo", ['resolve' => ['site.invalid' => '127.0.0.1']])->send()[0];

        $this->assertSame(200, $result['status']);
        $echo = json_decode($result['body'], true);
        $this->assertSame("site.invalid:{$port}", $echo['headers']['host']);
        $this->assertSame('/echo', $echo['path']);
    }

    public function testResolveAcceptsCurlEntries(): void {
        $port = parse_url(StubServer::url(), PHP_URL_PORT);

        $result = WebClient::create("http://other.invalid:{$port}/x", ['resolve' => ["other.invalid:{$port}:127.0.0.1"]])->send()[0];

        $this->assertSame(200, $result['status']);
    }

    public function testValidatorsAreInHeaders(): void {
        $result = WebClient::create(StubServer::url().'/text')->send()[0];

        $this->assertArrayHasKey('content-type', $result['headers']);
        $this->assertNull($result['file'], 'без sink файла нет');
        $this->assertSame('plain text', $result['body']);
    }
}
