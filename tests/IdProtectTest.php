<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

final class IdProtectTest extends TestCase
{
    private function adapter(FakeEnomClient $client): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
        ]);
        $adapter->setHttpClient($client);

        return $adapter;
    }

    private function domain(string $fqdn = 'example.com'): Registrar_Domain
    {
        $d = new Registrar_Domain();
        $d->setSld('example');
        $d->setTld('.com');

        return $d;
    }

    public function testEnablePrivacyRunsPurchaseServicesThenEnableServices(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=PurchaseServices\nDone=true\n",
            "ErrCount=0\nCommand=EnableServices\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->enablePrivacyProtection($this->domain()));
        $this->assertSame('PurchaseServices', $client->calls[0][2]['body']['command'] ?? '');
        $this->assertSame('EnableServices', $client->calls[1][2]['body']['command'] ?? '');
        $this->assertSame('WPPS', $client->calls[0][2]['body']['Service'] ?? '');
    }

    public function testDisablePrivacyUsesDisableServices(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=DisableServices\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->disablePrivacyProtection($this->domain()));
        $this->assertSame('DisableServices', $client->calls[0][2]['body']['command'] ?? '');
    }

    public function testReadIdProtectFromServiceSelectOption(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=ServiceSelect\ncurrent-svc=1120\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->readIdProtectEnabled($this->domain()));
    }

    public function testGetTldDetailsWppsAvailable(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=GetTLDDetails\nWPPSAvailable=1\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->idProtectSupportedForDomain($this->domain()));
    }
}