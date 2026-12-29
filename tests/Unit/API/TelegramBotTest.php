<?php

namespace ST_system\Tests\Unit\API;

use ST_system\API\Drivers\Bots\TelegramBot;
use ST_system\Tests\Support\StubServer;
use ST_system\Tests\TestCase;

final class TelegramBotTest extends TestCase {

    protected function setUp(): void {
        if (!extension_loaded('curl'))
            $this->markTestSkipped('ext-curl не установлен');

        // Заглушка работает по http://, а WebClient запрещает его при verify=true.
        TelegramBot::setConfig(['endpoint' => StubServer::url().'/api/bot', 'verify' => false, 'cache' => ['use' => false]]);
    }

    private function send(array $params): array {
        $response = TelegramBot::create('1:token')->call('sendMessage', $params);
        parse_str($response['body'], $response['form']);

        return $response;
    }

    public function testMessageGoesInPostBody(): void {
        $response = $this->send(['chat_id' => -1001234567890, 'text' => 'Привет']);

        $this->assertSame('POST', $response['method']);
        $this->assertSame('/api/bot1:token/sendMessage', $response['path']);
        $this->assertSame([], $response['query']);
        $this->assertSame(['chat_id' => '-1001234567890', 'text' => 'Привет'], $response['form']);
    }

    public function testLongTextIsNotPartOfUrl(): void {
        $text = str_repeat('я', 4096);

        $this->assertSame($text, $this->send(['chat_id' => 1, 'text' => $text])['form']['text']);
    }

    public function testHtmlKeepsEscapedText(): void {
        $response = $this->send([
            'chat_id'    => 1,
            'parse_mode' => 'HTML',
            'text'       => '<p>Ссылка: &lt;https://example.com/?a=1&amp;b=2&gt;</p><b>A &amp; B</b>',
        ]);

        $this->assertSame("Ссылка: &lt;https://example.com/?a=1&amp;b=2&gt;\n<b>A &amp; B</b>", $response['form']['text']);
    }
}
