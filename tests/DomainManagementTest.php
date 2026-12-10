<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

final class DomainManagementTest extends TestCase
{
    private function adapter(FakeEnomClient $client, array $options = []): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom(array_merge([
            'uid' => 'fixture-user',
            'api_token' => 'apitoken-secret',
            'end_user_ip' => '203.0.113.10',
        ], $options));
        $adapter->setHttpClient($client);

        return $adapter;
    }

    private function commandAt(FakeEnomClient $client, int $index): string
    {
        return (string) ($client->calls[$index][2]['body']['command'] ?? '');
    }

    public function testLockAndUnlockUseSetRegLock(): void
    {
        $ok = "ErrCount=0\nDone=true\nCommand=SetRegLock\n";
        $client = new FakeEnomClient([$ok, $ok]);
        $domain = enom_test_domain();
        $adapter = $this->adapter($client);
        $this->assertTrue($adapter->lock($domain));
        $this->assertSame('SetRegLock', $this->commandAt($client, 0));
        $this->assertSame('0', (string) ($client->calls[0][2]['body']['UnlockRegistrar'] ?? ''));
        $this->assertTrue($domain->getLocked());
        $this->assertTrue($adapter->unlock($domain));
        $this->assertSame('1', (string) ($client->calls[1][2]['body']['UnlockRegistrar'] ?? ''));
        $this->assertFalse($domain->getLocked());
    }

    public function testGetDomainDetailsSyncsRegLockFromGetRegLock(): void
    {
        $bodies = enom_domain_details_bodies(enom_fixture('getdomaininfo.xml'));
        $bodies[2] = "ErrCount=0\nreg-lock=1\nDone=true\n";
        $client = new FakeEnomClient($bodies);
        $domain = enom_test_domain();
        $domain->setLocked(false);
        $this->adapter($client)->getDomainDetails($domain);
        $this->assertTrue($domain->getLocked());
    }

    public function testGetEppRefusesWhenRegLockReportsLocked(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\nreg-lock=1\nDone=true\n"]);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage(Registrar_Adapter_Enom::MSG_EPP_UNLOCK_FIRST);
        $this->adapter($client)->getEpp(enom_test_domain());
    }

    public function testApiTokenIsSentAsPwParameter(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\nDone=true\n"]);
        $this->adapter($client)->testConnection();
        $this->assertSame('apitoken-secret', (string) ($client->calls[0][2]['body']['pw'] ?? ''));
    }

    public function testSandboxHostWhenTestModeEnabled(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\nDone=true\n"]);
        $adapter = $this->adapter($client);
        $adapter->enableTestMode();
        $adapter->testConnection();
        $host = (string) parse_url((string) ($client->calls[0][1] ?? ''), PHP_URL_HOST);
        $this->assertSame('resellertest.enom.com', $host);
    }

    public function testModifyContactSendsUaePostalPlaceholder(): void
    {
        $existing = "ErrCount=0\nRegistrantFirstName=Ada\nRegistrantLastName=Lovelace\nRegistrantEmailAddress=ada@example.com\nDone=true\n";
        $ok = "ErrCount=0\nDone=true\n";
        $contact = enom_test_contact(['state' => '', 'zip' => '', 'country' => 'AE']);
        $domain = enom_test_domain($contact);
        $client = new FakeEnomClient([$existing, $ok, $ok, $ok, $existing]);
        $adapter = $this->adapter($client);
        $adapter->contactsIrtpAcknowledged = true;
        $this->assertTrue($adapter->modifyContact($domain));
        $body = $client->calls[1][2]['body'];
        $this->assertSame('Contacts', $this->commandAt($client, 1));
        $this->assertSame(Registrar_Adapter_Enom::POSTAL_CODE_NONE, $body['RegistrantPostalCode'] ?? null);
        $this->assertSame('+971.500000000', $body['RegistrantPhone'] ?? null);
    }

    public function testIrtpOptOutSentOnRegistrantContactsWhenFlagSet(): void
    {
        $existing = "ErrCount=0\nRegistrantFirstName=Ada\nRegistrantLastName=Lovelace\nRegistrantEmailAddress=ada@example.com\nDone=true\n";
        $ok = "ErrCount=0\nDone=true\n";
        $client = new FakeEnomClient([$existing, $ok, $ok, $ok, $existing]);
        $adapter = $this->adapter($client);
        $adapter->contactsIrtpAcknowledged = true;
        $adapter->contactsIrtpOptOut = true;
        $adapter->modifyContact(enom_test_domain());
        $body = $client->calls[1][2]['body'];
        $this->assertSame('True', $body['IRTPOptOut'] ?? null);
    }

    public function testIrtpWarningWhenRegistrantEmailChangesWithoutAcknowledgement(): void
    {
        $existing = "ErrCount=0\nRegistrantFirstName=Ada\nRegistrantLastName=Lovelace\nRegistrantEmailAddress=old@example.com\nDone=true\n";
        $contact = enom_test_contact(['email' => 'new@example.com']);
        $client = new FakeEnomClient([$existing]);
        $adapter = $this->adapter($client);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage(Registrar_Adapter_Enom::MSG_IRTP_ACK_REQUIRED);
        $adapter->modifyContact(enom_test_domain($contact));
    }

    public function testReadRegistrantVerificationStatusFromGetContacts(): void
    {
        $reply = "ErrCount=0\nRAA_StatusDesc=Pending\nDone=true\n";
        $client = new FakeEnomClient([$reply]);
        $status = $this->adapter($client)->readRegistrantVerificationStatus(enom_test_domain());
        $this->assertSame(Registrar_Adapter_Enom::RAA_STATUS_PENDING, $status);
    }

    public function testReadRegistrantVerificationStatusMapsRaaStatusFalseToVerified(): void
    {
        $reply = "ErrCount=0\nRAA_Status=False\nDone=true\n";
        $client = new FakeEnomClient([$reply]);
        $status = $this->adapter($client)->readRegistrantVerificationStatus(enom_test_domain());
        $this->assertSame(Registrar_Adapter_Enom::RAA_STATUS_VERIFIED, $status);
    }
}