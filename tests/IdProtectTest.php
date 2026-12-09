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

    private function commandAt(FakeEnomClient $client, int $index): string
    {
        return (string) ($client->calls[$index][2]['body']['command'] ?? '');
    }

    private function bodyAt(FakeEnomClient $client, int $index): array
    {
        return $client->calls[$index][2]['body'] ?? [];
    }

  /** No existing WPPS subscription. */
    public function testFirstEnablePurchasesWithRenewNameZeroThenEnables(): void
    {
        $noSub = "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=0\nDone=true\n";
        $afterPurchase = "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=1\nWPPSEnabled=0\nWPPSExpDate=2030-01-01\nDone=true\n";
        $client = new FakeEnomClient([
            $noSub,
            "ErrCount=0\nCommand=PurchaseServices\nDone=true\n",
            $afterPurchase,
            "ErrCount=0\nCommand=EnableServices\nDone=true\n",
            "ErrCount=0\nCommand=GetRenew\nRenewName=1\nDone=true\n",
            "ErrCount=0\nCommand=SetRenew\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->enablePrivacyProtection($this->domain()));
        $this->assertSame('GetWPPSInfo', $this->commandAt($client, 0));
        $this->assertSame('PurchaseServices', $this->commandAt($client, 1));
        $this->assertSame(0, $this->bodyAt($client, 1)['RenewName'] ?? null);
        $this->assertSame('EnableServices', $this->commandAt($client, 3));
        $this->assertSame('GetRenew', $this->commandAt($client, 4));
        $this->assertSame('SetRenew', $this->commandAt($client, 5));
        $this->assertSame('0', $this->bodyAt($client, 5)['WPPSRenew'] ?? null);
        $this->assertSame('1', $this->bodyAt($client, 5)['RenewFlag'] ?? null);
    }

    public function testReEnableSkipsPurchaseWhenSubscriptionStillActive(): void
    {
        $activeDisabled = "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=1\nWPPSEnabled=0\nWPPSExpDate=2030-06-01\nDone=true\n";
        $client = new FakeEnomClient([
            $activeDisabled,
            "ErrCount=0\nCommand=EnableServices\nDone=true\n",
            "ErrCount=0\nCommand=GetRenew\nRenewName=0\nDone=true\n",
            "ErrCount=0\nCommand=SetRenew\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->enablePrivacyProtection($this->domain()));
        $this->assertSame('GetWPPSInfo', $this->commandAt($client, 0));
        $this->assertSame('EnableServices', $this->commandAt($client, 1));
        $this->assertCount(4, $client->calls);
    }

    public function testRenewIdProtectCallsRenewServices(): void
    {
        $enabled = "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=1\nWPPSEnabled=1\nWPPSExpDate=2031-06-01\nDone=true\n";
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=RenewServices\nDone=true\n",
            $enabled,
            "ErrCount=0\nCommand=GetRenew\nRenewName=1\nDone=true\n",
            "ErrCount=0\nCommand=SetRenew\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->renewIdProtect($this->domain()));
        $this->assertSame('RenewServices', $this->commandAt($client, 0));
        $this->assertSame('WPPS', $this->bodyAt($client, 0)['Service'] ?? '');
        $this->assertSame(1, $this->bodyAt($client, 0)['NumYears'] ?? null);
        $this->assertSame('SetRenew', $this->commandAt($client, 3));
    }

    public function testDisableTurnsOffServiceAndAutoRenew(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=DisableServices\nDone=true\n",
            "ErrCount=0\nCommand=GetRenew\nRenewName=1\nDone=true\n",
            "ErrCount=0\nCommand=SetRenew\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->disablePrivacyProtection($this->domain()));
        $this->assertSame('DisableServices', $this->commandAt($client, 0));
        $this->assertSame('SetRenew', $this->commandAt($client, 2));
        $this->assertSame('0', $this->bodyAt($client, 2)['WPPSRenew'] ?? null);
        $this->assertSame('1', $this->bodyAt($client, 2)['RenewFlag'] ?? null);
    }

    public function testSetRenewPreservesDomainRenewFlagFromGetRenew(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=1\nWPPSEnabled=1\nWPPSExpDate=2030-01-01\nDone=true\n",
            "ErrCount=0\nCommand=GetRenew\nRenewName=0\nDone=true\n",
            "ErrCount=0\nCommand=SetRenew\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->enablePrivacyProtection($this->domain()));
        $this->assertSame('GetRenew', $this->commandAt($client, 1));
        $this->assertSame('0', $this->bodyAt($client, 2)['RenewFlag'] ?? null);
        $this->assertSame('0', $this->bodyAt($client, 2)['WPPSRenew'] ?? null);
    }

    public function testReadIdProtectUsesGetWppsInfo(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nCommand=GetWPPSInfo\nWPPSExists=1\nWPPSEnabled=1\nWPPSExpDate=2030-01-01\nDone=true\n",
        ]);
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->readIdProtectEnabled($this->domain()));
        $this->assertSame('GetWPPSInfo', $this->commandAt($client, 0));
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