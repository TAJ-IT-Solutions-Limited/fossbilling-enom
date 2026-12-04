<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

/**
 * Purchase, Extend and TP_CreateOrder are reserved in a locked, atomic record before
 * they are sent. A record that is not cleared by a confirmed reply is never sent again.
 */
final class PaidLedgerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-ledger-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    private function removeTree(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    private function ledger(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'enom-paid-pending.json';
    }

    private function adapter(FakeEnomClient $client, ?CapturingBoxLog $log = null, array $options = []): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom(array_merge([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
        ], $options));
        $adapter->setHttpClient($client);
        $adapter->pendingFile = $this->ledger();
        $adapter->setLog($log ?? new CapturingBoxLog());

        return $adapter;
    }

    private function domain(string $sld = 'example', int $years = 1): Registrar_Domain
    {
        $domain = enom_test_domain();
        $domain->setSld($sld);
        $domain->setRegistrationPeriod($years);

        return $domain;
    }

    private function sends(string $command, FakeEnomClient ...$clients): int
    {
        $n = 0;
        foreach ($clients as $client) {
            foreach ($client->calls as $call) {
                if (($call[2]['body']['command'] ?? '') === $command) {
                    ++$n;
                }
            }
        }

        return $n;
    }

    /**
     * @return list<string>
     */
    private function commands(FakeEnomClient $client): array
    {
        return array_map(static fn (array $call): string => (string) ($call[2]['body']['command'] ?? ''), $client->calls);
    }

    private function domainInfo(string $expiration, string $owner = 'fixture-user', string $status = 'Registered'): string
    {
        return str_replace(
            ['4/1/2017 7:34:00 PM', 'enomtest_reseller', '<registrationstatus>Registered<'],
            [$expiration, $owner, '<registrationstatus>' . $status . '<'],
            enom_fixture('getdomaininfo.xml')
        );
    }

    private function enomDate(string $relative, string $base = 'now'): string
    {
        return gmdate('n/j/Y g:i:s A', (int) strtotime($relative, (int) strtotime($base)));
    }

    private function ok(): string
    {
        return "ErrCount=0\nDone=true\nRRPCode=200\nOrderID=1001\n";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function records(): array
    {
        $decoded = json_decode((string) file_get_contents($this->ledger()), true);
        $this->assertIsArray($decoded);
        $this->assertSame(2, $decoded['version'] ?? null);

        return $decoded['records'];
    }

    private function assertNotSentAgain(Registrar_Exception $e): void
    {
        $this->assertStringContainsString('not sent again', $e->getMessage());
        $this->assertStringContainsString('manual reconciliation', $e->getMessage());
    }

    public function testTwoConcurrentPurchasesSendOnlyOnce(): void
    {
        $second = new FakeEnomClient(["ErrCount=1\nErr1=Domain name not found\n"]);
        $secondError = null;
        $first = new FakeEnomClient([
            enom_fixture('check-free.txt'),
            function () use ($second, &$secondError): string {
                try {
                    $this->adapter($second)->registerDomain($this->domain());
                } catch (Registrar_Exception $e) {
                    $secondError = $e;
                }

                return $this->ok();
            },
        ]);

        $this->assertTrue($this->adapter($first)->registerDomain($this->domain()));
        $this->assertInstanceOf(Registrar_Exception::class, $secondError, 'the second attempt did not stop');
        $this->assertNotSentAgain($secondError);
        $this->assertSame(1, $this->sends('Purchase', $first, $second));
        $this->assertSame(['GetDomainInfo'], $this->commands($second));
    }

    public function testAHeldLockStopsThePurchase(): void
    {
        $lock = fopen($this->ledger() . '.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX));
        $client = new FakeEnomClient([enom_fixture('check-free.txt'), $this->ok()]);
        $adapter = $this->adapter($client);
        $adapter->pendingLockSeconds = 0.2;
        try {
            $adapter->registerDomain($this->domain());
            $this->fail('the Purchase ran while another attempt held the record');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('was not sent', $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame(0, $this->sends('Purchase', $client));
    }

    public function testAFailedSaveSendsNothing(): void
    {
        mkdir($this->ledger() . '.tmp');
        $client = new FakeEnomClient([enom_fixture('check-free.txt'), $this->ok()]);
        try {
            $this->adapter($client)->registerDomain($this->domain());
            $this->fail('the Purchase ran without a saved record');
        } catch (Registrar_Exception $e) {
            $this->assertStringContainsString('was not sent', $e->getMessage());
        }
        $this->assertSame(0, $this->sends('Purchase', $client));
    }

    public function testAMissingDataFolderSendsNothing(): void
    {
        foreach (['Purchase' => 'registerDomain', 'Extend' => 'renewDomain', 'TP_CreateOrder' => 'transferDomain'] as $command => $method) {
            $client = new FakeEnomClient([enom_fixture('check-free.txt'), $this->domainInfo('11/6/2026'), $this->ok(), $this->ok()]);
            $adapter = $this->adapter($client);
            $adapter->pendingFile = $this->dir . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'enom-paid-pending.json';
            try {
                $adapter->{$method}($this->domain());
                $this->fail($command . ' ran without a record');
            } catch (Registrar_Exception $e) {
                $this->assertStringContainsString('was not sent', $e->getMessage(), $command);
            }
            $this->assertSame(0, $this->sends($command, $client), $command);
        }
    }

    public function testACorruptRecordSendsNothing(): void
    {
        foreach (['{not json', '', '"text"', '{"version":2,"records":"x"}'] as $corrupt) {
            file_put_contents($this->ledger(), $corrupt);
            $client = new FakeEnomClient([enom_fixture('check-free.txt'), $this->ok()]);
            try {
                $this->adapter($client)->registerDomain($this->domain());
                $this->fail('a corrupt record read as "no pending order": ' . $corrupt);
            } catch (Registrar_Exception $e) {
                $this->assertStringContainsString('was not sent', $e->getMessage());
            }
            $this->assertSame([], $this->commands($client), $corrupt);
            $this->assertSame($corrupt, file_get_contents($this->ledger()), 'the corrupt record was overwritten');
        }
    }

    public function testACrashAfterTheSendIsNotSentAgain(): void
    {
        $snapshot = null;
        $first = new FakeEnomClient([
            enom_fixture('check-free.txt'),
            function () use (&$snapshot): string {
                $snapshot = file_get_contents($this->ledger());

                return $this->ok();
            },
        ]);
        $this->assertTrue($this->adapter($first)->registerDomain($this->domain()));
        $this->assertIsString($snapshot);
        // The process died after Enom took the order and before the record was cleared.
        file_put_contents($this->ledger(), $snapshot);

        $unproven = new FakeEnomClient(["ErrCount=1\nErr1=Domain name not found\n"]);
        try {
            $this->adapter($unproven)->registerDomain($this->domain());
            $this->fail('an unconfirmed reservation was sent again');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }
        $this->assertSame(['GetDomainInfo'], $this->commands($unproven));
        $this->assertCount(1, $this->records());

        $proven = new FakeEnomClient([$this->domainInfo($this->enomDate('+1 year'))]);
        $this->assertTrue($this->adapter($proven)->registerDomain($this->domain()));
        $this->assertSame(['GetDomainInfo'], $this->commands($proven));
        $this->assertSame([], $this->records());
        $this->assertSame(1, $this->sends('Purchase', $first, $unproven, $proven));
    }

    public function testTwoDomainsSavedConcurrentlyAreBothKept(): void
    {
        $other = new FakeEnomClient([enom_fixture('check-free.txt'), 'THROW Connection reset by peer']);
        $first = new FakeEnomClient([
            enom_fixture('check-free.txt'),
            function () use ($other): string {
                try {
                    $this->adapter($other)->registerDomain($this->domain('other'));
                } catch (Registrar_Exception) {
                }

                throw new RuntimeException('Connection reset by peer');
            },
        ]);
        try {
            $this->adapter($first)->registerDomain($this->domain());
            $this->fail('a transport error was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }

        $domains = array_column($this->records(), 'domain');
        sort($domains);
        $this->assertSame(['example.com', 'other.com'], $domains);
        foreach ($this->records() as $record) {
            $this->assertSame('unknown', $record['state']);
            $this->assertSame('Purchase', $record['operation']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $record['op_id']);
        }
    }

    public function testEveryTransportErrorOnAPaidCommandIsOutcomeUnknown(): void
    {
        foreach (['Connection reset by peer', 'SSL handshake failed', 'Idle timeout reached'] as $error) {
            $file = $this->ledger();
            @unlink($file);
            $client = new FakeEnomClient([$this->domainInfo('11/6/2026'), 'THROW ' . $error]);
            try {
                $this->adapter($client)->renewDomain($this->domain());
                $this->fail('the transport error was treated as success: ' . $error);
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $records = $this->records();
            $this->assertCount(1, $records, $error);
            $this->assertSame('unknown', array_values($records)[0]['state'], $error);

            $retry = new FakeEnomClient([$this->domainInfo('11/6/2026')]);
            try {
                $this->adapter($retry)->renewDomain($this->domain());
                $this->fail('the renewal was sent again after: ' . $error);
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame(0, $this->sends('Extend', $retry), $error);
        }
    }

    public function testAnHttpErrorOrAnUnreadableReplyOnAPaidCommandIsOutcomeUnknown(): void
    {
        foreach (["<html><body>Bad gateway</body></html>", "ErrCount=0\n"] as $reply) {
            @unlink($this->ledger());
            $client = new FakeEnomClient([enom_fixture('check-free.txt'), $reply]);
            try {
                $this->adapter($client)->registerDomain($this->domain());
                $this->fail('an unconfirmed Purchase was treated as done');
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame('unknown', array_values($this->records())[0]['state']);
        }
    }

    public function testAnExplicitEnomRefusalClearsTheReservation(): void
    {
        $client = new FakeEnomClient([enom_fixture('check-free.txt'), "ErrCount=1\nErr1=Domain not available\nDone=true\n"]);
        try {
            $this->adapter($client)->registerDomain($this->domain());
            $this->fail('the refusal was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertSame('Domain not available', $e->getMessage());
        }
        $this->assertSame([], $this->records());
    }

    public function testTheKeyIncludesTheAccountAndTheMode(): void
    {
        $first = new FakeEnomClient([enom_fixture('check-free.txt'), 'THROW Connection reset by peer']);
        try {
            $this->adapter($first)->registerDomain($this->domain());
        } catch (Registrar_Exception) {
        }

        $otherAccount = new FakeEnomClient([enom_fixture('check-free.txt'), $this->ok()]);
        $this->assertTrue($this->adapter($otherAccount, null, ['uid' => 'second-user'])->registerDomain($this->domain()));
        $this->assertSame(1, $this->sends('Purchase', $otherAccount));

        $sandbox = new FakeEnomClient([enom_fixture('check-free.txt'), $this->ok()]);
        $adapter = $this->adapter($sandbox);
        $adapter->enableTestMode();
        $this->assertTrue($adapter->registerDomain($this->domain()));
        $this->assertSame(1, $this->sends('Purchase', $sandbox));

        $this->assertCount(1, $this->records());
        $raw = (string) file_get_contents($this->ledger());
        $this->assertStringNotContainsString('fixture-pass', $raw);
        $this->assertStringNotContainsString('fixture-user', $raw);
    }

    public function testARenewalIsReconciledOnlyByAnExpiryLaterByTheRequestedYears(): void
    {
        $first = new FakeEnomClient([$this->domainInfo('11/6/2026 7:34:00 PM'), 'THROW Connection reset by peer']);
        try {
            $this->adapter($first)->renewDomain($this->domain('example', 2));
            $this->fail('the transport error was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }
        $this->assertSame(['GetDomainInfo', 'Extend'], $this->commands($first));
        $this->assertSame('2026-11-06', array_values($this->records())[0]['expiry_before']);

        foreach (['11/6/2026', '11/6/2027', '11/5/2028'] as $notEnough) {
            $retry = new FakeEnomClient([$this->domainInfo($notEnough)]);
            try {
                $this->adapter($retry)->renewDomain($this->domain('example', 2));
                $this->fail('an expiry of ' . $notEnough . ' was accepted for a two-year renewal');
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame(['GetDomainInfo'], $this->commands($retry));
        }

        $otherOwner = new FakeEnomClient([$this->domainInfo('11/6/2028', 'someone-else')]);
        try {
            $this->adapter($otherOwner)->renewDomain($this->domain('example', 2));
            $this->fail('a domain in another account was accepted');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }

        $done = new FakeEnomClient([$this->domainInfo('11/6/2028 7:34:00 PM')]);
        $this->assertTrue($this->adapter($done)->renewDomain($this->domain('example', 2)));
        $record = array_values($this->records())[0];
        $this->assertSame('remote_confirmed', $record['state'], 'the renewal is kept until FOSSBilling records it');
        $this->assertSame('2028-11-06', $record['target']);
        $this->assertSame(1, $this->sends('Extend', $first, $done));
    }

    public function testARenewalWithoutATrustedExpirySendsNothing(): void
    {
        foreach (["ErrCount=1\nErr1=Domain name not found\n", "ErrCount=0\nDone=true\n", $this->domainInfo('soon')] as $reply) {
            $client = new FakeEnomClient([$reply, $this->ok()]);
            try {
                $this->adapter($client)->renewDomain($this->domain());
                $this->fail('Extend ran without the expiry before the send');
            } catch (Registrar_Exception $e) {
                $this->assertStringContainsString('was not sent', $e->getMessage());
            }
            $this->assertSame(['GetDomainInfo'], $this->commands($client));
        }
    }

    public function testARegistrationIsReconciledOnlyWhenRegisteredToThisAccount(): void
    {
        $first = new FakeEnomClient([enom_fixture('check-free.txt'), 'THROW Connection reset by peer']);
        try {
            $this->adapter($first)->registerDomain($this->domain('example', 3));
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }

        $refused = [
            'OrderID=0 Done=false' => "ErrCount=0\nOrderID=0\nDone=false\n",
            'an OrderID alone' => "ErrCount=0\nOrderID=8841\nDone=true\n",
            'not registered' => "ErrCount=1\nErr1=Domain name not found\n",
            'another account' => $this->domainInfo($this->enomDate('+3 years'), 'someone-else'),
            'not registered status' => $this->domainInfo($this->enomDate('+3 years'), 'fixture-user', 'Expired'),
            'one year only' => $this->domainInfo($this->enomDate('+1 year')),
        ];
        foreach ($refused as $case => $reply) {
            $retry = new FakeEnomClient([$reply]);
            try {
                $this->adapter($retry)->registerDomain($this->domain('example', 3));
                $this->fail('reconciled on ' . $case);
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame(['GetDomainInfo'], $this->commands($retry), $case);
            $this->assertSame('xml', $retry->calls[0][2]['body']['responsetype'], $case);
        }

        $done = new FakeEnomClient([$this->domainInfo($this->enomDate('+3 years'), 'FIXTURE-USER')]);
        $this->assertTrue($this->adapter($done)->registerDomain($this->domain('example', 3)));
        $this->assertSame([], $this->records());
        $this->assertSame(1, $this->sends('Purchase', $first, $done));
    }

    public function testATransferIsReconciledWithTheTransferStatusCommand(): void
    {
        $first = new FakeEnomClient([enom_fixture('check-taken.xml'), 'THROW Connection reset by peer']);
        try {
            $this->adapter($first)->transferDomain($this->domain());
            $this->fail('the transport error was treated as success');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }

        $today = gmdate('n/j/Y g:i:s A');
        $refused = [
            'the documented canceled orders' => enom_fixture('tp_getdetailsbydomain.txt'),
            'a canceled order today' => "ErrCount=0\nordercount=1\norderid1=91\norderdate1={$today}\nstatusid1=27\nDone=true\n",
            'an old open order' => "ErrCount=0\nordercount=1\norderid1=91\norderdate1=9/27/2010 2:26:09 AM\nstatusid1=14\nDone=true\n",
            'no order' => "ErrCount=1\nErr1=Domain is not in a transfer order\n",
            'order id 0' => "ErrCount=0\nordercount=1\norderid1=0\norderdate1={$today}\nstatusid1=14\nDone=true\n",
            'not done' => "ErrCount=0\nordercount=1\norderid1=91\norderdate1={$today}\nstatusid1=14\nDone=false\n",
        ];
        foreach ($refused as $case => $reply) {
            $retry = new FakeEnomClient([$reply]);
            try {
                $this->adapter($retry)->transferDomain($this->domain());
                $this->fail('reconciled on ' . $case);
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame(['TP_GetDetailsByDomain'], $this->commands($retry), $case);
        }

        $done = new FakeEnomClient([
            "ErrCount=0\nordercount=2\norderid1=90\norderdate1=9/27/2010 2:26:09 AM\nstatusid1=32\norderid2=91\norderdate2={$today}\nstatusid2=14\nDone=true\n",
        ]);
        $this->assertTrue($this->adapter($done)->transferDomain($this->domain()));
        $this->assertSame([], $this->records());
        $this->assertSame(1, $this->sends('TP_CreateOrder', $first, $done));
    }

    public function testATransferOrderIdCountsOnlyWhenNonZeroAndDone(): void
    {
        foreach (["ErrCount=0\nTransferOrderID=91\n", "ErrCount=0\nDone=true\nTransferOrderID=0\n", "ErrCount=0\nDone=false\nTransferOrderID=91\nRRPCode=200\n"] as $reply) {
            @unlink($this->ledger());
            $client = new FakeEnomClient([enom_fixture('check-taken.xml'), $reply]);
            try {
                $this->adapter($client)->transferDomain($this->domain());
                $this->fail('accepted: ' . $reply);
            } catch (Registrar_Exception $e) {
                $this->assertNotSentAgain($e);
            }
            $this->assertSame('unknown', array_values($this->records())[0]['state']);
        }

        @unlink($this->ledger());
        $client = new FakeEnomClient([enom_fixture('check-taken.xml'), "ErrCount=0\nDone=true\nTransferOrderID=91\n"]);
        $this->assertTrue($this->adapter($client)->transferDomain($this->domain()));
        $this->assertSame([], $this->records());
    }

    public function testARecordFromTheUnreleasedTimeoutBuildIsNotSentAgain(): void
    {
        file_put_contents($this->ledger(), json_encode([
            'purchase:example.com' => [
                'domain' => 'example.com',
                'operation' => 'Purchase',
                'order_id' => '8841',
                'time' => gmdate('c'),
            ],
        ]));
        $orderIdOnly = new FakeEnomClient(["ErrCount=0\nOrderID=8841\nDone=true\n"]);
        try {
            $this->adapter($orderIdOnly)->registerDomain($this->domain());
            $this->fail('the old OrderID check was trusted');
        } catch (Registrar_Exception $e) {
            $this->assertNotSentAgain($e);
        }
        $this->assertSame(0, $this->sends('Purchase', $orderIdOnly));

        $done = new FakeEnomClient([$this->domainInfo($this->enomDate('+1 year'))]);
        $this->assertTrue($this->adapter($done)->registerDomain($this->domain()));
        $this->assertSame([], $this->records());
    }
}
