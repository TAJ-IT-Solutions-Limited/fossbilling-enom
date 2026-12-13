<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

/**
 * fossbilling-enom-02: a code Enom returns (one this session never sent) must not reach a
 * log line, an exception or the diagnostic metadata, whatever shape the reply has.
 */
final class SecretDiagnosticsTest extends TestCase
{
    private const CODE = 'NEWEPP-7Q4ZK9';

    private string $ledger = '';

    protected function setUp(): void
    {
        $this->ledger = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-secret-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        foreach ([$this->ledger, $this->ledger . '.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function adapter(FakeEnomClient $client, CapturingBoxLog $log): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom(['uid' => 'fixture-user', 'pw' => 'fixture-pass', 'end_user_ip' => '203.0.113.10']);
        $adapter->setHttpClient($client);
        $adapter->pendingFile = $this->ledger;
        $adapter->setLog($log);

        return $adapter;
    }

    private static function everything(CapturingBoxLog $log, string ...$more): string
    {
        return implode("\n", [...$log->errors, ...$log->warnings, ...$log->infos, ...$log->debugs, ...$more]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function authCodeReplies(): array
    {
        $code = self::CODE;

        return [
            'XML without ErrCount' => ["<?xml version=\"1.0\"?><interface-response><AuthCode>{$code}</AuthCode><Done>true</Done></interface-response>"],
            'XML CDATA with error text and ErrCount 0' => ["<?xml version=\"1.0\"?><interface-response><ErrCount>0</ErrCount><errors><Err1>Busy</Err1></errors><AuthCode><![CDATA[{$code}]]></AuthCode></interface-response>"],
            'namespaced XML element' => ["<?xml version=\"1.0\"?><r xmlns:e=\"urn:x\"><e:EPPCode>{$code}</e:EPPCode><ErrCount>x</ErrCount></r>"],
            'lowercase authinfo with an error and a success code' => ["<?xml version=\"1.0\"?><interface-response><ErrCount>1</ErrCount><RRPCode>200</RRPCode><authinfo>{$code}</authinfo></interface-response>"],
            'JSON' => ["{\"AuthCode\":\"{$code}\",\"ErrCount\":0}"],
            'text with Done=false' => ["ErrCount=0\nDone=false\nAuthCode={$code}\n"],
            'HTML page' => ["<html><body><p>Your code: {$code}</p></body></html>"],
        ];
    }

    /**
     * @dataProvider authCodeReplies
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('authCodeReplies')]
    public function testAnUnexpectedAuthCodeReplyLeavesNoTrace(string $reply): void
    {
        $log = new CapturingBoxLog();
        $adapter = $this->adapter(new FakeEnomClient([$reply]), $log);
        $message = '';
        try {
            $adapter->getEpp(enom_test_domain());
            $this->fail('an unexpected reply was accepted');
        } catch (Registrar_Exception $e) {
            $message = $e->getMessage();
        }

        $all = self::everything($log, $message);
        self::assertStringNotContainsString(self::CODE, $all);
        self::assertStringNotContainsString('fixture-pass', $all);
        self::assertNotSame([], [...$log->errors, ...$log->warnings], 'the failure is still logged');
    }

    public function testASecretBearingReplyIsLoggedBySizeAndReasonOnly(): void
    {
        $log = new CapturingBoxLog();
        $adapter = $this->adapter(new FakeEnomClient(["<interface-response><Note>opaque-value-123</Note></interface-response>"]), $log);
        try {
            $adapter->getEpp(enom_test_domain());
        } catch (Registrar_Exception) {
        }

        $all = self::everything($log);
        self::assertStringNotContainsString('opaque-value-123', $all, 'no body text for a secret-bearing command');
        self::assertStringContainsString('ErrCount is not a count', $all);
        self::assertMatchesRegularExpression('/bytes=\d+/', $all);
    }

    public function testACodeEnomReturnedIsRedactedFromLaterLogs(): void
    {
        $log = new CapturingBoxLog();
        $client = new FakeEnomClient([
            "ErrCount=0\nreg-lock=0\nDone=true\n",
            "ErrCount=0\nDone=true\nEPPEmailMessage=Email has been sent.\nAuthCode=" . self::CODE . "\n",
            "ErrCount=1\nErr1=Domain example.com not found\n",
            enom_get_domain_details_sidecars()[0],
            enom_get_domain_details_sidecars()[1],
        ]);
        $adapter = $this->adapter($client, $log);

        try {
            $adapter->getEpp(enom_test_domain());
            self::fail('getEpp must not return the auth code');
        } catch (Registrar_Exception $e) {
            self::assertSame(Registrar_Adapter_Enom::MSG_EPP_EMAILED, $e->getMessage());
        }
        try {
            $adapter->getDomainDetails(enom_test_domain());
        } catch (Registrar_Exception $e) {
            self::assertStringNotContainsString(self::CODE, $e->getMessage());
        }
        self::assertStringNotContainsString(self::CODE, self::everything($log));
    }

    public function testTheBalanceDiagnosticKeepsItsSnippetWithXmlSecretsMasked(): void
    {
        $log = new CapturingBoxLog();
        $reply = '<interface-response><ErrCount>x</ErrCount><Note>WAF block page 42</Note><AuthCode><![CDATA[' . self::CODE . ']]></AuthCode><PW>leak-me</PW></interface-response>';
        $out = $this->adapter(new FakeEnomClient([$reply]), $log)->testApi();

        self::assertStringContainsString('WAF block page 42', (string) $out['body_snippet']);
        $all = self::everything($log, json_encode($out, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::CODE, $all);
        self::assertStringNotContainsString('leak-me', $all);
    }

    public function testNoWriteOrDomainCommandLogsItsBody(): void
    {
        $adapter = new ReflectionClass(Registrar_Adapter_Enom::class);
        $allowed = $adapter->getConstant('SNIPPET_COMMANDS');
        self::assertSame(
            [
                'GetBalance',
                'Check',
                'PE_GetRetailPricing',
                'PE_GetProductPrice',
                'CertGetCerts',
                'CertGetCertDetail',
                'CertGetApproverEmail',
                'CertParseCSR',
            ],
            $allowed
        );
    }
}
