<?php

namespace ST_system\Tests\Unit\API;

use ST_system\API\Drivers\CRM\Yclients;
use ST_system\Tests\Support\StubServer;
use ST_system\Tests\TestCase;

final class YclientsTest extends TestCase {

    protected function setUp(): void {
        if (!extension_loaded('curl'))
            $this->markTestSkipped('ext-curl не установлен');

        // Заглушка работает по http://, а WebClient запрещает его при verify=true.
        Yclients::setConfig(['verify' => false, 'delay_ms' => 0]);
    }

    private function api(array $params = [], string $path = '/api'): Yclients {
        return Yclients::create($params + [
            'endpoint'      => StubServer::app(__DIR__.'/../../Support/yclients-router.php').$path,
            'partner_token' => 'partner',
            'app_token'     => 'app',
            'user_token'    => 'user',
        ]);
    }

    public function testPublicMethodUsesPartnerToken(): void {
        $companies = $this->api()->companies(7);

        $this->assertSame(1, $companies[0]['id']);
        $this->assertSame('Bearer partner', $companies[0]['auth']);
    }

    public function testPrivateMethodUsesTokenOfApiMode(): void {
        $this->assertSame('Bearer app', $this->api()->staff(5)[0]['auth']);
        $this->assertSame('Bearer partner, User user', $this->api(['api' => Yclients::API_LEGACY])->staff(5)[0]['auth']);
    }

    public function testCreateBookingFormPostsToListAddress(): void {
        // Заглушка возвращает номер формы только на POST по адресу списка
        $this->assertSame(42, $this->api()->createBookingForm(5, 'Барбер', 3));
    }

    public function testHttpErrorCarriesStatusAndMessage(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('Нет доступа');

        $this->api([], '/denied')->staff(5);
    }

    public function testMissingTokenIsReported(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('app_token');

        $this->api(['app_token' => ''])->staff(5);
    }

    public function testUnknownApiModeIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);

        Yclients::create(['api' => 'soap']);
    }
}
