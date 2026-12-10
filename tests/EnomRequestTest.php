<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

final class EnomRequestTest extends TestCase
{
    private string $ledger = '';

    protected function setUp(): void
    {
        $this->ledger = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-request-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        foreach ([$this->ledger, $this->ledger . '.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function adapter(FakeEnomClient $client): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
        ]);
        $adapter->setHttpClient($client);
        $adapter->pendingFile = $this->ledger;

        return $adapter;
    }

    private function body(array $fields): FakeEnomClient
    {
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        return new FakeEnomClient([implode("\n", $lines) . "\n"]);
    }

    /**
     * A register or transfer sends Check first, then the paid command.
     */
    private function paid(array $fields, string $check = 'check-free.txt'): FakeEnomClient
    {
        return new FakeEnomClient([enom_fixture($check), $this->lines($fields)]);
    }

    private function lines(array $fields): string
    {
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function paidBody(FakeEnomClient $client): array
    {
        $this->assertSame('Check', $client->calls[0][2]['body']['command']);

        return $client->calls[1][2]['body'];
    }

    /**
     * @return list<string>
     */
    private function commands(FakeEnomClient $client): array
    {
        return array_map(static fn (array $call): string => (string) ($call[2]['body']['command'] ?? ''), $client->calls);
    }

    public function testPurchaseExtendTransferAndModifyArePostedWithoutThePasswordInTheUrl(): void
    {
        $ok = ['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200', 'OrderID' => '55'];
        $cases = [
            'registerDomain' => 'Purchase',
            'renewDomain' => 'Extend',
            'transferDomain' => 'TP_CreateOrder',
            'modifyNs' => 'ModifyNS',
        ];
        foreach ($cases as $method => $command) {
            $client = match ($command) {
                'Purchase' => $this->paid($ok),
                'TP_CreateOrder' => $this->paid($ok, 'check-taken.xml'),
                'Extend' => new FakeEnomClient([enom_fixture('getdomaininfo.xml'), $this->lines($ok)]),
                default => $this->body($ok),
            };
            $domain = enom_test_domain();
            $this->assertTrue($this->adapter($client)->{$method}($domain));
            $call = $client->calls[count($client->calls) - 1];
            $this->assertCount($command === 'ModifyNS' ? 1 : 2, $client->calls);
            $this->assertSame('POST', $call[0]);
            $this->assertSame('https://reseller.enom.com/interface.asp', $call[1]);
            $this->assertArrayNotHasKey('query', $call[2]);
            $body = $call[2]['body'];
            $this->assertSame($command, $body['command']);
            $this->assertSame('fixture-user', $body['uid']);
            $this->assertSame('fixture-pass', $body['pw']);
            $this->assertStringNotContainsString('fixture-pass', $call[1]);
        }
    }

    public function testTransferUsesIndexedEnomFields(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200', 'TransferOrderID' => '77'], 'check-taken.xml');
        $this->adapter($client)->transferDomain(enom_test_domain());
        $body = $this->paidBody($client);
        $this->assertSame('Autoverification', $body['OrderType']);
        $this->assertSame('1', $body['DomainCount']);
        $this->assertSame('example', $body['SLD1']);
        $this->assertSame('com', $body['TLD1']);
        $this->assertSame('epp-code', $body['AuthInfo1']);
        $this->assertArrayNotHasKey('SLD', $body);
        $this->assertArrayNotHasKey('AuthInfo', $body);
        $this->assertSame('Ada Lovelace', $body['RegistrantFirstName'] . ' ' . $body['RegistrantLastName']);
    }

    public function testMissingErrCountIsRejected(): void
    {
        $client = new FakeEnomClient(["<html><title>Attention Required</title><body>blocked</body></html>\n"]);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('unexpected response: check credentials / IP allow-list / WAF');
        $this->adapter($client)->isDomainAvailable(enom_test_domain());
    }

    public function testDoneFalseIsRejected(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'false', 'RRPCode' => '200']);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('It was not sent again and needs manual reconciliation');
        $this->adapter($client)->registerDomain(enom_test_domain());
    }

    public function testUnexpectedRrpCodeIsRejected(): void
    {
        $client = new FakeEnomClient([enom_fixture('getdomaininfo.xml'), "ErrCount=0\nDone=true\nRRPCode=540\n"]);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Enom did not confirm Extend for example.com');
        $this->adapter($client)->renewDomain(enom_test_domain());
    }

    public function testRegistrationRefusesAMissingCountry(): void
    {
        $contact = enom_test_contact(['country' => '']);
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Registrant Country is required');
        $this->adapter($client)->registerDomain(enom_test_domain($contact));
    }

    public function testNameserversComeFromTheDocumentedDnsEntries(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<interface-response>
  <ErrCount>0</ErrCount>
  <Done>true</Done>
  <services>
    <entry name="dnsserver">
      <configuration>
        <dns>ns1.example.net</dns>
        <dns>ns2.example.net</dns>
      </configuration>
    </entry>
  </services>
</interface-response>
XML;
        $client = new FakeEnomClient(enom_domain_details_bodies($xml));
        $domain = enom_test_domain();
        $domain->setRegistrationTime(1710000000);
        $this->adapter($client)->getDomainDetails($domain);
        $this->assertSame('xml', $client->calls[0][2]['body']['responsetype']);
        $this->assertSame('ns1.example.net', $domain->getNs1());
        $this->assertSame('ns2.example.net', $domain->getNs2());
        $this->assertSame(1710000000, $domain->getRegistrationTime());
    }

    public function testUaeRegistrationFillsStateFromTheCityAndUsesThePostalPlaceholder(): void
    {
        $contact = enom_test_contact(['state' => '', 'zip' => '']);
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $this->assertTrue($this->adapter($client)->registerDomain(enom_test_domain($contact)));
        $body = $this->paidBody($client);
        $this->assertSame('Abu Dhabi', $body['RegistrantCity']);
        $this->assertSame('Abu Dhabi', $body['RegistrantStateProvince']);
        $this->assertSame('AE', $body['RegistrantCountry']);
        $this->assertSame(Registrar_Adapter_Enom::POSTAL_CODE_NONE, $body['RegistrantPostalCode']);
    }

    public function testRegistrationRefusesAMissingPostalCodeOutsideTheNoCodeList(): void
    {
        $contact = enom_test_contact(['country' => 'US', 'state' => 'WA', 'zip' => '']);
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Registrant PostalCode is required');
        $this->adapter($client)->registerDomain(enom_test_domain($contact));
    }

    public function testQueuedPurchaseCodeIsSuccess(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '1300', 'OrderID' => '42']);
        $this->assertTrue($this->adapter($client)->registerDomain(enom_test_domain()));
    }

    public function testRegistrationRefusesAMissingCity(): void
    {
        $contact = enom_test_contact(['city' => '']);
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Registrant City is required');
        $this->adapter($client)->registerDomain(enom_test_domain($contact));
    }

    public function testTransferOmitsMissingContactFields(): void
    {
        $contact = enom_test_contact(['city' => '', 'state' => '', 'zip' => '']);
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'OrderID' => '88'], 'check-taken.xml');
        $this->assertTrue($this->adapter($client)->transferDomain(enom_test_domain($contact)));
        $body = $this->paidBody($client);
        $this->assertSame('epp-code', $body['AuthInfo1']);
        $this->assertArrayNotHasKey('RegistrantFirstName', $body);
        $this->assertArrayNotHasKey('RegistrantCity', $body);
        $this->assertArrayNotHasKey('RegistrantStateProvince', $body);
        $this->assertArrayNotHasKey('RegistrantPostalCode', $body);
        $this->assertArrayNotHasKey('Done', $body);
        $this->assertArrayNotHasKey('RRPCode', $body);
    }

    public function testNestedGetDomainInfoKeepsServicesAndReadsStatus(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<interface-response>
  <GetDomainInfo>
    <status>
      <registrationstatus>Registered</registrationstatus>
      <expiration>10/17/2027 9:43:20 PM</expiration>
    </status>
    <services>
      <entry name="dnsserver">
        <configuration>
          <dns>ns1.nested.example</dns>
          <dns>ns2.nested.example</dns>
        </configuration>
      </entry>
    </services>
  </GetDomainInfo>
  <ErrCount>0</ErrCount>
</interface-response>
XML;
        $client = new FakeEnomClient(enom_domain_details_bodies($xml));
        $domain = new EnomStatusDomain();
        $domain->setSld('example');
        $domain->setTld('com');
        $this->adapter($client)->getDomainDetails($domain);
        $this->assertSame('ns1.nested.example', $domain->getNs1());
        $this->assertSame('ns2.nested.example', $domain->getNs2());
        $this->assertSame('Registered', $domain->status);
        $this->assertSame('2027-10-17', gmdate('Y-m-d', (int) $domain->getExpirationTime()));
    }

    public function testTransferPendingConsentIsSuccess(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<interface-response>
 <transferorder>
  <transferorderid>445413</transferorderid>
  <statusid>4</statusid>
  <statusdesc>Processing</statusdesc>
  <transferorderdetail>
   <statusid>100</statusid>
   <statusdesc>Pending consent</statusdesc>
  </transferorderdetail>
 </transferorder>
 <ErrCount>0</ErrCount>
 <Done>true</Done>
</interface-response>
XML;
        $client = new FakeEnomClient([enom_fixture('check-taken.xml'), $xml]);
        $this->assertTrue($this->adapter($client)->transferDomain(enom_test_domain()));
    }

    public function testEnomDatesKeepTheCalendarDayInTheBillingTimezone(): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Asia/Dubai', 'America/New_York'] as $zone) {
                date_default_timezone_set($zone);
                foreach (['11/6/2027', '11/6/2027 7:34:00 PM'] as $raw) {
                    $client = new FakeEnomClient(enom_domain_details_bodies($this->lines(['ErrCount' => '0', 'expiration' => $raw])));
                    $domain = enom_test_domain();
                    $this->adapter($client)->getDomainDetails($domain);
                    $stamp = (int) $domain->getExpirationTime();
                    $this->assertSame('2027-11-06', gmdate('Y-m-d', $stamp), $zone . ' ' . $raw);
                    $this->assertSame('2027-11-06', date('Y-m-d', $stamp), $zone . ' ' . $raw);
                }
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testAvailabilityAcceptsAnIndexedRrpCode(): void
    {
        $client = $this->body(['ErrCount' => '0', 'DomainName1' => 'free.example', 'RRPCode1' => '210']);
        $this->assertTrue($this->adapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testAvailabilityAcceptsAnIndexedTakenCode(): void
    {
        $client = $this->body(['ErrCount' => '0', 'DomainName1' => 'taken.example', 'RRPCode1' => '211']);
        $this->assertFalse($this->adapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testPurchaseWithoutNameserversUsesEnomDefaultDns(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $domain = enom_test_domain();
        $domain->setNs1('');
        $domain->setNs2('');
        $domain->setNs3('');
        $domain->setNs4('');
        $this->assertTrue($this->adapter($client)->registerDomain($domain));
        $body = $this->paidBody($client);
        $this->assertSame('default', $body['UseDNS']);
        $this->assertArrayNotHasKey('NS1', $body);
    }

    public function testPurchaseWithNameserversDoesNotSendUseDns(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $domain = enom_test_domain();
        $domain->setNs1('ns1.example.net');
        $domain->setNs2('ns2.example.net');
        $this->assertTrue($this->adapter($client)->registerDomain($domain));
        $body = $this->paidBody($client);
        $this->assertSame('ns1.example.net', $body['NS1']);
        $this->assertArrayNotHasKey('UseDNS', $body);
    }

    public function testNameserverRequestOmitsEmptySlots(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $domain = enom_test_domain();
        $domain->setNs1('ns1.example.net');
        $domain->setNs2('ns2.example.net');
        $this->assertTrue($this->adapter($client)->modifyNs($domain));
        $body = $client->calls[0][2]['body'];
        $this->assertSame('ns1.example.net', $body['NS1']);
        $this->assertSame('ns2.example.net', $body['NS2']);
        $this->assertArrayNotHasKey('NS3', $body);
        $this->assertArrayNotHasKey('NS4', $body);
    }

    public function testModifyNsRefusesAnEmptyNameserverList(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true']);
        $domain = enom_test_domain();
        $domain->setNs1('');
        $domain->setNs2('');
        try {
            $this->adapter($client)->modifyNs($domain);
            $this->fail('modifyNs with no nameservers must throw');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('At least two nameservers are required', $e->getMessage());
        }
        $this->assertSame([], $client->calls, 'no request may reach Enom');
    }

    public function testPurchaseWithOneNameserverUsesDefaultDns(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $domain = enom_test_domain();
        $domain->setNs1('ns1.example.net');
        $domain->setNs2('');
        $log = new CapturingBoxLog();
        $adapter = $this->adapter($client);
        $adapter->setLog($log);
        $this->assertTrue($adapter->registerDomain($domain));
        $body = $this->paidBody($client);
        $this->assertSame('default', $body['UseDNS']);
        $this->assertArrayNotHasKey('NS1', $body);
        $this->assertCount(1, $log->warnings);
        $this->assertStringContainsString('examplecom', $log->warnings[0]);
        $this->assertStringContainsString('1', $log->warnings[0]);
    }

    public function testModifyNsRefusesASingleNameserver(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true']);
        $domain = enom_test_domain();
        $domain->setNs1('ns1.example.net');
        $domain->setNs2('');
        try {
            $this->adapter($client)->modifyNs($domain);
            $this->fail('modifyNs with one nameserver must throw');
        } catch (Registrar_Exception $e) {
            $this->assertSame('At least two nameservers are required to update the delegation', $e->getMessage());
        }
        $this->assertSame([], $client->calls, 'no request may reach Enom');
    }

    public function testTransferUppercasesTheCountryCode(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200', 'TransferOrderID' => '91'], 'check-taken.xml');
        $this->adapter($client)->transferDomain(enom_test_domain(enom_test_contact(['country' => 'ae'])));
        $this->assertSame('AE', $this->paidBody($client)['RegistrantCountry']);
    }

    public function testGetEppEmailsTransferCodeViaSynchAuthInfo(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nreg-lock=0\nDone=true\n",
            $this->lines(['ErrCount' => '0', 'EPPEmailMessage' => 'Email has been sent.', 'Done' => 'true']),
        ]);
        $log = new CapturingBoxLog();
        $adapter = $this->adapter($client);
        $adapter->setLog($log);
        try {
            $adapter->getEpp(enom_test_domain());
            $this->fail('getEpp must signal email success without returning the auth code');
        } catch (Registrar_Exception $e) {
            $this->assertSame(Registrar_Adapter_Enom::MSG_EPP_EMAILED, $e->getMessage());
            $this->assertSame(Registrar_Adapter_Enom::EPP_EMAILED_CODE, $e->getCode());
        }
        $body = $client->calls[1][2]['body'];
        $this->assertSame('True', $body['EmailEPP'] ?? null);
        $this->assertSame('True', $body['RunSynchAutoInfo'] ?? null);
        $joined = implode("\n", array_merge($log->infos, $log->warnings, $log->errors));
        $this->assertStringNotContainsString('ABC123', $joined);
    }

    public function testGetEppExplainsContactSupportWhenSynchAuthInfoFails(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nreg-lock=0\nDone=true\n",
            $this->lines(['ErrCount' => '1', 'Err1' => 'Command not found']),
        ]);
        $log = new CapturingBoxLog();
        $adapter = $this->adapter($client);
        $adapter->setLog($log);
        try {
            $adapter->getEpp(enom_test_domain());
            $this->fail('getEpp must throw when Enom refuses SynchAuthInfo');
        } catch (Registrar_Exception $e) {
            $this->assertClientAuthCodeFailure($e, $log, 'Command not found');
        }
    }

    private function assertClientAuthCodeFailure(Registrar_Exception $e, CapturingBoxLog $log, string $staffDetail): void
    {
        $message = $e->getMessage();
        $this->assertSame(
            'The transfer (auth) code could not be retrieved automatically. Please contact support to receive it.',
            $message
        );
        $this->assertStringNotContainsString('Enom', $message);
        $this->assertStringNotContainsString('SynchAuthInfo', $message);
        $this->assertSame(3004, $e->getCode());
        $line = implode("\n", $log->warnings);
        $this->assertStringNotContainsString('ada@example.com', $line);
        $this->assertStringNotContainsString('fixture-pass', $line);
        $this->assertStringContainsString('examplecom', $line);
        $this->assertStringContainsString($staffDetail, $line);
        $this->assertStringContainsString('SynchAuthInfo failed', $line);
    }

    public function testAWriteWithoutDoneOrRrpCodeFailsClosed(): void
    {
        $client = $this->paid(['ErrCount' => '0']);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Enom did not confirm Purchase for example.com');
        $this->adapter($client)->registerDomain(enom_test_domain());
    }

    public function testAReadWithoutDoneOrRrpCodeStaysAvailableFromTheFlag(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Available' => 'true']);
        $this->assertTrue($this->adapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testAnHttpErrorIsATransportFailure(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true']);
        $client->status = 503;
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('Enom HTTP request failed');
        $this->adapter($client)->registerDomain(enom_test_domain());
    }

    public function testAPurchaseTimeoutKeepsTheRecordAndDoesNotBuyAgain(): void
    {
        $client = new FakeEnomClient([
            enom_fixture('check-free.txt'),
            "THROW timeout\n",
        ]);
        $log = new CapturingBoxLog();
        $adapter = $this->adapter($client);
        $adapter->setLog($log);
        try {
            $adapter->registerDomain(enom_test_domain());
            $this->fail('the timeout was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertSame(
                'Enom did not confirm Purchase for example.com. It was not sent again and needs manual reconciliation in the Enom account.',
                $e->getMessage()
            );
        }
        $this->assertSame(['Check', 'Purchase'], $this->commands($client));
        $this->assertStringContainsString('outcome unknown, record kept', implode("\n", $log->errors));
    }

    public function testARetryAfterAPurchaseTimeoutDoesNotBuyAgain(): void
    {
        $client = new FakeEnomClient([
            enom_fixture('check-free.txt'),
            "THROW timeout\n",
        ]);
        try {
            $this->adapter($client)->registerDomain(enom_test_domain());
            $this->fail('the timeout was treated as success');
        } catch (Registrar_Exception) {
        }

        $expiry = gmdate('n/j/Y g:i:s A', (int) strtotime('+1 year'));
        $retry = new FakeEnomClient([
            str_replace(['4/1/2017 7:34:00 PM', 'enomtest_reseller'], [$expiry, 'fixture-user'], enom_fixture('getdomaininfo.xml')),
        ]);
        $this->assertTrue($this->adapter($retry)->registerDomain(enom_test_domain()));
        $this->assertSame(['GetDomainInfo'], $this->commands($retry));
        $this->assertSame(['Check', 'Purchase'], $this->commands($client));
    }

    public function testCronSendsTheConfiguredEndUserIp(): void
    {
        $client = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200']);
        $this->adapter($client)->registerDomain(enom_test_domain());
        $this->assertSame('203.0.113.10', $this->paidBody($client)['EndUserIP']);
    }

    private function premiumAdapter(FakeEnomClient $client, string $url = 'https://tajhost.com/contact'): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
            'premium_contact_url' => $url,
        ]);
        $adapter->setHttpClient($client);
        $adapter->pendingFile = $this->ledger;

        return $adapter;
    }

    private function assertPremiumRefusal(Registrar_Exception $e, string $url = 'https://tajhost.com/contact'): void
    {
        $this->assertSame('Premium domain — price on request. Contact us: ' . $url, $e->getMessage());
        $this->assertSame(Registrar_Adapter_Enom::PREMIUM_ERROR_CODE, $e->getCode());
    }

    public function testPremiumAvailableNameIsNotReportedAsAvailable(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-premium.xml')]);
        $log = new CapturingBoxLog();
        $adapter = $this->premiumAdapter($client);
        $adapter->setLog($log);
        try {
            $adapter->isDomainAvailable(enom_test_domain());
            $this->fail('a premium name was reported as available');
        } catch (Registrar_Exception $e) {
            $this->assertPremiumRefusal($e);
        }
        $this->assertSame(['Check'], $this->commands($client));
        $this->assertStringContainsString('price=999.00', implode("\n", $log->warnings));
    }

    public function testNormalAvailableNameIsAvailable(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-free.txt')]);
        $this->assertTrue($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testTakenNameIsNotAvailable(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-taken.xml')]);
        $this->assertFalse($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testTakenPremiumNameIsNotAvailableAndDoesNotThrow(): void
    {
        $client = $this->body(['ErrCount' => '0', 'RRPCode' => '211', 'IsPremiumName' => 'true', 'PremiumPrice' => '500.00']);
        $this->assertFalse($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));
    }

    public function testAMissingPremiumFlagOnAValidReplyIsNotPremium(): void
    {
        $client = $this->body(['ErrCount' => '0', 'RRPCode' => '210', 'Done' => 'true']);
        $this->assertTrue($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));

        $paid = $this->paid(['ErrCount' => '0', 'Done' => 'true', 'RRPCode' => '200'], 'check-free.txt');
        $this->assertTrue($this->premiumAdapter($paid)->registerDomain(enom_test_domain()));
    }

    public function testAMissingPremiumFlagWithoutAResultCodeIsNotAvailableAndNotBought(): void
    {
        $client = $this->body(['ErrCount' => '0', 'Done' => 'true']);
        $this->assertFalse($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));

        $paid = new FakeEnomClient(["ErrCount=0\nDone=true\n", "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        try {
            $this->premiumAdapter($paid)->registerDomain(enom_test_domain());
            $this->fail('a Check without a result code allowed a Purchase');
        } catch (Registrar_Exception $e) {
            $this->assertSame('The premium status of this domain could not be confirmed. Please contact support.', $e->getMessage());
        }
        $this->assertSame(['Check'], $this->commands($paid));
    }

    public function testEapNameIsRefused(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-eap.xml')]);
        try {
            $this->premiumAdapter($client)->isDomainAvailable(enom_test_domain());
            $this->fail('an EAP name was reported as available');
        } catch (Registrar_Exception $e) {
            $this->assertPremiumRefusal($e);
        }
    }

    public function testVersionTwoPremiumReplyIsNeverSold(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-v2-premium.xml')]);
        $this->assertFalse($this->premiumAdapter($client)->isDomainAvailable(enom_test_domain()));

        $paid = new FakeEnomClient([enom_fixture('check-v2-premium.xml'), "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        $this->expectException(Registrar_Exception::class);
        try {
            $this->premiumAdapter($paid)->registerDomain(enom_test_domain());
        } finally {
            $this->assertSame(['Check'], $this->commands($paid));
        }
    }

    public function testPremiumRegistrationNeverSendsPurchase(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-premium.xml'), "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        try {
            $this->premiumAdapter($client)->registerDomain(enom_test_domain());
            $this->fail('a premium name was purchased');
        } catch (Registrar_Exception $e) {
            $this->assertPremiumRefusal($e);
        }
        $this->assertSame(['Check'], $this->commands($client));
    }

    public function testPremiumTransferNeverSendsTpCreateOrder(): void
    {
        $client = new FakeEnomClient([
            "ErrCount=0\nRRPCode=211\nIsPremiumName=true\nPremiumPrice=2500.00\nDone=true\n",
            "ErrCount=0\nDone=true\nTransferOrderID=5\n",
        ]);
        try {
            $this->premiumAdapter($client)->transferDomain(enom_test_domain());
            $this->fail('a premium transfer was ordered');
        } catch (Registrar_Exception $e) {
            $this->assertPremiumRefusal($e);
        }
        $this->assertSame(['Check'], $this->commands($client));
    }

    public function testATakenPremiumNameIsRefusedByTheTransferCheck(): void
    {
        $client = $this->body(['ErrCount' => '0', 'RRPCode' => '211', 'IsPremiumName' => 'true', 'PremiumPrice' => '500.00']);
        $log = new CapturingBoxLog();
        $adapter = $this->premiumAdapter($client);
        $adapter->setLog($log);
        try {
            $adapter->isDomaincanBeTransferred(enom_test_domain());
            $this->fail('a premium name passed the transfer check');
        } catch (Registrar_Exception $e) {
            $this->assertPremiumRefusal($e);
        }
        $this->assertSame(['Check'], $this->commands($client));
        $this->assertStringContainsString('refused before transfer check', implode("\n", $log->warnings));
    }

    public function testTheTransferCheckForNormalNames(): void
    {
        $this->assertTrue($this->premiumAdapter(new FakeEnomClient([enom_fixture('check-taken.xml')]))->isDomaincanBeTransferred(enom_test_domain()));
        $this->assertFalse($this->premiumAdapter(new FakeEnomClient([enom_fixture('check-free.txt')]))->isDomaincanBeTransferred(enom_test_domain()));
        $this->assertTrue($this->premiumAdapter($this->body(['ErrCount' => '0', 'Available' => 'false']))->isDomaincanBeTransferred(enom_test_domain()));
        $this->assertFalse($this->premiumAdapter($this->body(['ErrCount' => '0', 'Done' => 'true']))->isDomaincanBeTransferred(enom_test_domain()));
        $this->assertFalse($this->premiumAdapter(new FakeEnomClient(["ErrCount=1\nErr1=Service unavailable\n"]))->isDomaincanBeTransferred(enom_test_domain()));
    }

    public function testAVersionTwoPremiumNameIsRefusedByTheTransferCheck(): void
    {
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionCode(Registrar_Adapter_Enom::PREMIUM_ERROR_CODE);
        $this->premiumAdapter(new FakeEnomClient([enom_fixture('check-v2-premium.xml')]))->isDomaincanBeTransferred(enom_test_domain());
    }

    public function testACheckErrorBeforePurchaseSendsNoPurchase(): void
    {
        $client = new FakeEnomClient(["ErrCount=1\nErr1=Service unavailable\n", "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        $this->expectException(Registrar_Exception::class);
        try {
            $this->premiumAdapter($client)->registerDomain(enom_test_domain());
        } finally {
            $this->assertSame(['Check'], $this->commands($client));
        }
    }

    public function testPremiumMessageWithoutAContactUrl(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-premium.xml')]);
        try {
            $this->premiumAdapter($client, '')->isDomainAvailable(enom_test_domain());
            $this->fail('a premium name was reported as available');
        } catch (Registrar_Exception $e) {
            $this->assertSame('Premium domain — price on request. Please contact us.', $e->getMessage());
        }
    }

    public function testANonHttpContactUrlIsIgnored(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-premium.xml')]);
        try {
            $this->premiumAdapter($client, 'javascript:alert(1)')->isDomainAvailable(enom_test_domain());
            $this->fail('a premium name was reported as available');
        } catch (Registrar_Exception $e) {
            $this->assertSame('Premium domain — price on request. Please contact us.', $e->getMessage());
        }
    }

    public function testTheContactUrlIsARegistrarSetting(): void
    {
        $form = Registrar_Adapter_Enom::getConfig()['form'];
        $this->assertArrayHasKey('premium_contact_url', $form);
        $this->assertFalse($form['premium_contact_url'][1]['required']);
    }

    public function testRetailPricingReadsEveryTldFromTheDocumentedTextReply(): void
    {
        foreach (['pe_getretailpricing.txt', 'pe_getretailpricing-colon.txt'] as $fixture) {
            $client = new FakeEnomClient([enom_fixture($fixture)]);
            $rows = $this->adapter($client)->getRetailPricing();
            $body = $client->calls[0][2]['body'];
            $this->assertSame('PE_GetRetailPricing', $body['command']);
            $this->assertSame('1', $body['TLDOnly']);
            $this->assertSame('1', $body['Years']);
            $this->assertCount(2, $rows, $fixture);
            $this->assertSame([
                'tld' => 'com',
                'register' => '12.00',
                'register_enabled' => 'true',
                'renew' => '18.00',
                'renew_enabled' => 'true',
                'transfer' => '22.00',
                'transfer_enabled' => 'true',
                'cost_register' => '8.95',
                'cost_renew' => '8.95',
                'cost_transfer' => '8.95',
            ], $rows[0], $fixture);
            $this->assertSame('net', $rows[1]['tld']);
            $this->assertSame('10.21', $rows[1]['renew']);
            $this->assertSame('9.00', $rows[1]['cost_transfer']);
        }
    }

    public function testRetailPricingWithoutDoneIsRefused(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\ntld1=com\nregisterprice1=12.00\n"]);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('PE_GetRetailPricing was not completed');
        $this->adapter($client)->getRetailPricing();
    }

    public function testRetailPricingWithoutRowsIsRefused(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\nDone=true\nCommand=PE_GETRETAILPRICING\n"]);
        $this->expectException(Registrar_Exception::class);
        $this->expectExceptionMessage('PE_GetRetailPricing returned no TLD rows');
        $this->adapter($client)->getRetailPricing();
    }

    public function testProductCostReadsTheDocumentedPrice(): void
    {
        $client = new FakeEnomClient([enom_fixture('pe_getproductprice.txt')]);
        $this->assertSame('8.95', $this->adapter($client)->getProductCost('.COM', 16));
        $body = $client->calls[0][2]['body'];
        $this->assertSame('PE_GetProductPrice', $body['command']);
        $this->assertSame('16', $body['ProductType']);
        $this->assertSame('com', $body['TLD']);
    }

    public function testProductCostRefusesANonDomainProduct(): void
    {
        $client = new FakeEnomClient([enom_fixture('pe_getproductprice.txt')]);
        try {
            $this->adapter($client)->getProductCost('com', 72);
            $this->fail('a non-domain product type was sent');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('only reads domain', $e->getMessage());
        }
        $this->assertSame([], $client->calls);
    }
}

final class EnomStatusDomain extends Registrar_Domain
{
    public ?string $status = null;

    public function setStatus($status): void
    {
        $this->status = is_string($status) ? $status : null;
    }
}
