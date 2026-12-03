<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

/**
 * Malformed, contradictory and JSON replies fail closed. Secrets never reach a log line
 * or an exception message.
 */
final class ReplyGuardTest extends TestCase
{
    private string $ledger = '';

    protected function setUp(): void
    {
        $this->ledger = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-guard-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        foreach ([$this->ledger, $this->ledger . '.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function adapter(FakeEnomClient $client, ?CapturingBoxLog $log = null): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
        ]);
        $adapter->setHttpClient($client);
        $adapter->pendingFile = $this->ledger;
        $adapter->setLog($log ?? new CapturingBoxLog());

        return $adapter;
    }

    private function sends(FakeEnomClient $client, string $command): int
    {
        return count(array_filter(
            $client->calls,
            static fn (array $call): bool => ($call[2]['body']['command'] ?? '') === $command
        ));
    }

    private function call(Registrar_Adapter_Enom $adapter, string $method, array $args): mixed
    {
        $ref = new ReflectionMethod($adapter, $method);

        return $ref->invokeArgs($adapter, $args);
    }

    public function testErrCountMustBeANonNegativeInteger(): void
    {
        foreach (['garbage', '-1', '', '1.5', '0x0', ' '] as $count) {
            $client = new FakeEnomClient(["ErrCount={$count}\nRRPCode=210\nDone=true\n"]);
            try {
                $this->adapter($client)->isDomainAvailable(enom_test_domain());
                $this->fail('ErrCount ' . var_export($count, true) . ' was accepted');
            } catch (Registrar_Exception $e) {
                $this->assertStringContainsString('unexpected response', $e->getMessage(), $count);
            }
        }
    }

    public function testAMalformedErrCountBeforeAPurchaseSendsNoPurchase(): void
    {
        foreach (['garbage', '-1', ''] as $count) {
            $client = new FakeEnomClient(["ErrCount={$count}\nRRPCode=210\nIsPremiumName=false\n", "ErrCount=0\nDone=true\nRRPCode=200\n"]);
            try {
                $this->adapter($client)->registerDomain(enom_test_domain());
                $this->fail('Purchase followed ErrCount ' . $count);
            } catch (Registrar_Exception) {
            }
            $this->assertSame(0, $this->sends($client, 'Purchase'), $count);
        }
    }

    public function testAGarbageRrpCodeNeverAllowsAPurchase(): void
    {
        foreach (['garbage', '', '-210', '999', '211'] as $code) {
            $client = new FakeEnomClient(["ErrCount=0\nRRPCode={$code}\nIsPremiumName=false\nDone=true\n", "ErrCount=0\nDone=true\nRRPCode=200\n"]);
            try {
                $this->adapter($client)->registerDomain(enom_test_domain());
                $this->fail('Purchase followed RRPCode ' . var_export($code, true));
            } catch (Registrar_Exception) {
            }
            $this->assertSame(0, $this->sends($client, 'Purchase'), $code);
        }
    }

    public function testAGarbageRrpCodeIsNotTransferable(): void
    {
        foreach (['garbage', '', '999'] as $code) {
            $client = new FakeEnomClient(["ErrCount=0\nRRPCode={$code}\nDone=true\n"]);
            $this->assertFalse($this->adapter($client)->isDomaincanBeTransferred(enom_test_domain()), $code);
        }
    }

    public function testAPurchaseWithAnUnknownRrpCodeIsNotSuccess(): void
    {
        foreach (['garbage', '210', '0'] as $code) {
            @unlink($this->ledger);
            $client = new FakeEnomClient([enom_fixture('check-free.txt'), "ErrCount=0\nDone=true\nRRPCode={$code}\n"]);
            try {
                $this->adapter($client)->registerDomain(enom_test_domain());
                $this->fail('Purchase RRPCode ' . $code . ' was treated as success');
            } catch (Registrar_Exception $e) {
                $this->assertStringContainsString('manual reconciliation', $e->getMessage());
            }
        }
    }

    public function testAnErrorTextWithErrCountZeroFailsClosed(): void
    {
        $client = new FakeEnomClient(["ErrCount=0\nErr1=Domain not available\nRRPCode=210\nDone=true\n", "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        try {
            $this->adapter($client)->registerDomain(enom_test_domain());
            $this->fail('a contradictory Check allowed a Purchase');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('unexpected response', $e->getMessage());
        }
        $this->assertSame(0, $this->sends($client, 'Purchase'));
    }

    public function testDoneFalseWithSuccessCodesFailsClosed(): void
    {
        $check = new FakeEnomClient(["ErrCount=0\nRRPCode=210\nDone=false\n"]);
        try {
            $this->adapter($check)->isDomainAvailable(enom_test_domain());
            $this->fail('Done=false was read as a result');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('unexpected response', $e->getMessage());
        }

        $purchase = new FakeEnomClient([enom_fixture('check-free.txt'), "ErrCount=0\nDone=false\nRRPCode=200\nOrderID=77\n"]);
        try {
            $this->adapter($purchase)->registerDomain(enom_test_domain());
            $this->fail('Done=false with RRPCode 200 was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('manual reconciliation', $e->getMessage());
        }
    }

    public function testAJsonReplyIsRefused(): void
    {
        $premium = '{"ErrCount":0,"RRPCode":210,"IsPremiumName":true,"PremiumPrice":"999.00","Done":true}';
        $client = new FakeEnomClient([$premium, "ErrCount=0\nDone=true\nRRPCode=200\n"]);
        try {
            $this->adapter($client)->registerDomain(enom_test_domain());
            $this->fail('a JSON Check reply allowed a Purchase');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('unexpected response', $e->getMessage());
        }
        $this->assertSame(0, $this->sends($client, 'Purchase'));

        $available = new FakeEnomClient([$premium]);
        try {
            $this->adapter($available)->isDomainAvailable(enom_test_domain());
            $this->fail('a JSON Check reply was read');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('unexpected response', $e->getMessage());
        }
    }

    public function testBooleanValuesAreReadByThePremiumGuard(): void
    {
        $adapter = $this->adapter(new FakeEnomClient([]));
        $this->assertTrue($this->call($adapter, '_isPremium', [['IsPremiumName' => true]]));
        $this->assertTrue($this->call($adapter, '_isPremium', [['Domains' => ['Domain' => ['IsPremium' => true]]]]));
        $this->assertFalse($this->call($adapter, '_isPremium', [['IsPremiumName' => false]]));
        $this->assertSame('true', $this->call($adapter, '_firstKey', [['Done' => true], ['Done']]));
        $this->assertSame('false', $this->call($adapter, '_deepKey', [['a' => ['IsEAP' => false]], ['IsEAP']]));
    }

    public function testSecretsAreRedactedInAnyCaseAndPosition(): void
    {
        $adapter = $this->adapter(new FakeEnomClient([]));
        $cases = [
            'pw=fixture-pass',
            'PW=fixture-pass&uid=x',
            'x Pw=fixture-pass y',
            '?command=Check&pW=fixture-pass',
            'password: fixture-pass',
            'AuthCode=epp-code',
            'authcode: epp-code',
            'EPPCode=epp-code',
            'AuthInfo1=epp-code&AuthInfo2=epp-code',
            '"authinfo1":"epp-code"',
            'pw%3Dfixture-pass',
        ];
        foreach ($cases as $case) {
            $out = $this->call($adapter, '_redactSecrets', [$case]);
            $this->assertStringNotContainsString('fixture-pass', $out, $case);
            $this->assertStringNotContainsString('epp-code', $out, $case);
        }
    }

    public function testATransportErrorDoesNotLeakTheTokenOrTheAuthCode(): void
    {
        $log = new CapturingBoxLog();
        $client = new FakeEnomClient([
            enom_fixture('check-taken.xml'),
            'THROW POST https://reseller.enom.com/interface.asp?uid=fixture-user&PW=fixture-pass&AuthInfo1=epp-code failed: token fixture-pass rejected, code epp-code',
        ]);
        try {
            $this->adapter($client, $log)->transferDomain(enom_test_domain());
            $this->fail('the transport error was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertStringNotContainsString('fixture-pass', $e->getMessage());
            $this->assertStringNotContainsString('epp-code', $e->getMessage());
        }
        $lines = implode("\n", array_merge($log->errors, $log->warnings, $log->infos, $log->debugs));
        $this->assertStringContainsString('failed', $lines);
        $this->assertStringNotContainsString('fixture-pass', $lines);
        $this->assertStringNotContainsString('epp-code', $lines);
    }

    public function testAnEnomErrorTextDoesNotLeakTheTokenOrTheAuthCode(): void
    {
        $log = new CapturingBoxLog();
        $client = new FakeEnomClient([
            enom_fixture('check-taken.xml'),
            "ErrCount=2\nErr1=Bad PW=fixture-pass\nErr2=AuthInfo1 epp-code is invalid\nDone=true\n",
        ]);
        try {
            $this->adapter($client, $log)->transferDomain(enom_test_domain());
            $this->fail('the refusal was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertStringNotContainsString('fixture-pass', $e->getMessage());
            $this->assertStringNotContainsString('epp-code', $e->getMessage());
            $this->assertStringContainsString('is invalid', $e->getMessage());
        }
        $lines = implode("\n", array_merge($log->errors, $log->warnings, $log->infos, $log->debugs));
        $this->assertStringNotContainsString('fixture-pass', $lines);
        $this->assertStringNotContainsString('epp-code', $lines);
    }
}
