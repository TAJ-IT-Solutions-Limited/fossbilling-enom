<?php

declare(strict_types=1);

namespace FOSSBilling {
    if (!interface_exists(InjectionAwareInterface::class)) {
        interface InjectionAwareInterface
        {
            public function setDi(\Pimple\Container $di): void;

            public function getDi(): ?\Pimple\Container;
        }
    }

    if (!class_exists(InformationException::class)) {
        class InformationException extends Exception
        {
        }
    }
}

namespace Pimple {
    if (!class_exists(Container::class)) {
        class Container implements \ArrayAccess
        {
            private array $values = [];

            public function offsetExists(mixed $offset): bool
            {
                return array_key_exists($offset, $this->values);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->values[$offset];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->values[$offset] = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->values[$offset]);
            }
        }
    }
}

namespace {
    use PHPUnit\Framework\TestCase;
    use Symfony\Contracts\HttpClient\HttpClientInterface;
    use Symfony\Contracts\HttpClient\ResponseInterface;
    use Symfony\Contracts\HttpClient\ResponseStreamInterface;

    require_once __DIR__ . '/FakeEnomClient.php';

    if (!class_exists('Model_TldRegistrar')) {
        class Model_TldRegistrar
        {
            public ?int $id = null;
            public ?string $name = null;
            public ?string $registrar = null;
            public ?string $config = null;
            public ?int $test_mode = null;
        }
    }

    if (!class_exists('Model_ServiceDomain')) {
        #[\AllowDynamicProperties]
        class Model_ServiceDomain
        {
        }
    }

    /**
     * One Enom account with one domain. GetDomainInfo shows the current expiry, Extend moves it
     * on and is counted. A failure can be queued for the next call of a command.
     */
    final class FakeEnomRegistry implements HttpClientInterface
    {
        public int $extends = 0;

        public int $order = 5000;

        /** @var array<string, list<string>> command => queued 'THROW …' or reply bodies */
        public array $next = [];

        /** @var array<string, \Closure(): void> command => runs once while that request is in flight */
        public array $during = [];

        public function __construct(public int $expiry)
        {
        }

        public function withOptions(array $options): static
        {
            return $this;
        }

        public function request(string $method, string $url, array $options = []): ResponseInterface
        {
            $body = $options['body'] ?? [];
            $command = (string) ($body['command'] ?? '');
            if (isset($this->during[$command])) {
                $during = $this->during[$command];
                unset($this->during[$command]);
                $during();
            }
            $queued = null;
            if (($this->next[$command] ?? []) !== []) {
                $queued = array_shift($this->next[$command]);
            }
            if ($queued !== null && str_starts_with($queued, 'THROW ')) {
                if ($command === 'Extend' && str_contains($queued, 'after the charge')) {
                    $this->extend((int) $body['NumYears']);
                }
                throw new RuntimeException(substr($queued, 6));
            }
            if ($queued !== null) {
                return new FakeEnomResponse($queued);
            }

            return new FakeEnomResponse(match ($command) {
                'GetDomainInfo' => $this->info(),
                'Extend' => $this->extend((int) $body['NumYears']),
                default => throw new RuntimeException('unexpected Enom command ' . $command),
            });
        }

        public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
        {
            return new FakeEnomStream();
        }

        public function day(): string
        {
            return gmdate('Y-m-d', $this->expiry);
        }

        private function extend(int $years): string
        {
            ++$this->extends;
            $this->expiry = (int) strtotime('+' . $years . ' year', $this->expiry);

            return "ErrCount=0\nDone=true\nRRPCode=200\nOrderID=" . (++$this->order) . "\n";
        }

        private function info(): string
        {
            return str_replace(
                ['4/1/2017 7:34:00 PM', 'enomtest_reseller'],
                [gmdate('n/j/Y g:i:s A', $this->expiry), 'fixture-user'],
                enom_fixture('getdomaininfo.xml')
            );
        }
    }

    /**
     * A paid renewal invoice item run by FOSSBilling 0.8.9, with the real Servicedomain service.
     *
     * The task part follows ServiceInvoiceItem::executeTask() (TASK_RENEW), Order\Service::renewOrder()
     * and renewFromOrder(): action_renew() (renewDomain, then syncWhois, which stores the service),
     * then the order expiry and status are saved, then the item is marked executed. Any exception
     * counts an attempt; after MAX_TASK_ATTEMPTS = 3 the item is failed until an admin requeues it.
     * $fail names the local step whose database write fails on the next run.
     */
    final class HostRenewal
    {
        public string $status = 'pending_payment';

        public int $attempts = 0;

        public ?string $fail = null;

        private ?string $failedStep = null;

        /** @var list<string> */
        public array $errors = [];

        public function __construct(private readonly \Box\Mod\Servicedomain\Service $core, private readonly \Model_ClientOrder $order, public readonly Model_ServiceDomain $service, private readonly \Closure $whenExecuted)
        {
        }

        public function run(): bool
        {
            if ($this->status === 'executed' || $this->status === 'failed') {
                return $this->status === 'executed';
            }
            // The next run loads the service row from the database, so an unsaved change is lost.
            $stored = $this->service->expires_at;
            $this->failedStep = null;
            try {
                $this->core->action_renew($this->order);
                $this->failAt('order');
                $this->failAt('executed');
                $this->status = 'executed';
                ($this->whenExecuted)($this);

                return true;
            } catch (\Throwable $e) {
                if ($this->failedStep === 'service') {
                    $this->service->expires_at = $stored;
                }
                $this->errors[] = $e->getMessage();
                if (++$this->attempts >= 3) {
                    $this->status = 'failed';
                }

                return false;
            }
        }

        public function requeue(): void
        {
            if ($this->status === 'failed') {
                $this->status = 'pending_payment';
                $this->attempts = 0;
            }
        }

        public function failAt(string $step): void
        {
            if ($this->fail === $step) {
                $this->fail = null;
                $this->failedStep = $step;
                throw new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        }
    }

    /**
     * fossbilling-enom-01: after Enom confirms Extend, a failure in a later local step must not
     * lead to a second paid Extend for the same payment, however long the retry waits.
     */
    final class RenewalLifecycleTest extends TestCase
    {
        private const CORE = __DIR__ . '/fossbilling-0.8.9/core/Servicedomain/Service.php';

        private const CORE_SHA256 = 'ecb702e286b8346052b5e4f8b337ef7dcac039be67813bc856bcf69b57da9f51';

        private string $dir = '';

        private int $now = 0;

        protected function setUp(): void
        {
            if (\PHP_VERSION_ID < 80300) {
                $this->markTestSkipped('FOSSBilling 0.8.9 needs PHP 8.3');
            }
            $this->assertSame(self::CORE_SHA256, hash_file('sha256', self::CORE), 'the core file is not the 0.8.9 original');
            if (!defined('PATH_LIBRARY')) {
                define('PATH_LIBRARY', dirname(__DIR__) . '/src/library');
            }
            require_once self::CORE;
            date_default_timezone_set('UTC');
            $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-renewal-' . bin2hex(random_bytes(6));
            mkdir($this->dir);
            $this->now = (int) strtotime('2026-10-23 08:00:00 UTC');
        }

        protected function tearDown(): void
        {
            if ($this->dir === '') {
                return;
            }
            foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($this->dir)) {
                rmdir($this->dir);
            }
        }

        /**
         * @return array{0: HostRenewal, 1: FakeEnomRegistry, 2: object}
         */
        private function host(?\Closure $whenExecuted = null): array
        {
            $enom = new FakeEnomRegistry((int) strtotime('2026-11-06 19:34:00 UTC'));
            $service = new Model_ServiceDomain();
            foreach (['id' => 3, 'client_id' => 9, 'tld_registrar_id' => 1, 'sld' => 'example', 'tld' => '.com', 'period' => 1, 'locked' => 1, 'transfer_code' => null, 'expires_at' => '2026-11-06 19:34:00'] as $field => $value) {
                $service->{$field} = $value;
            }
            foreach (['ns1', 'ns2', 'ns3', 'ns4', 'contact_email', 'contact_first_name', 'contact_last_name', 'contact_city', 'contact_postcode', 'contact_country', 'contact_state', 'contact_phone', 'contact_phone_cc', 'contact_company', 'contact_address1', 'contact_address2'] as $field) {
                $service->{$field} = null;
            }
            $order = new \Model_ClientOrder();
            $db = new class {
                public ?HostRenewal $item = null;

                public function load(string $model, mixed $id): object
                {
                    return match ($model) {
                        'TldRegistrar' => new Model_TldRegistrar(),
                        'Client' => (object) ['email' => 'ada@example.com', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'city' => 'Abu Dhabi', 'postcode' => '00001', 'country' => 'AE', 'state' => 'AZ', 'phone' => '500000000', 'phone_cc' => '971', 'company' => '', 'address_1' => '1 Example Road', 'address_2' => '', 'birthday' => '', 'company_number' => ''],
                    };
                }

                public function store(object $model): int
                {
                    $this->item?->failAt('service');

                    return 3;
                }
            };
            $log = new CapturingBoxLog();
            $adapters = function () use ($enom, $log): Registrar_Adapter_Enom {
                $adapter = new Registrar_Adapter_Enom(['uid' => 'fixture-user', 'pw' => 'fixture-pass', 'end_user_ip' => '203.0.113.10']);
                $adapter->setHttpClient($enom);
                $adapter->setLog($log);
                $adapter->pendingFile = $this->dir . DIRECTORY_SEPARATOR . 'enom-paid-pending.json';
                $adapter->clock = fn (): int => $this->now;

                return $adapter;
            };
            $core = new class($adapters) extends \Box\Mod\Servicedomain\Service {
                public function __construct(private readonly \Closure $adapters)
                {
                    parent::__construct();
                }

                public function registrarGetRegistrarAdapter(\Model_TldRegistrar $r, ?\Model_ClientOrder $order = null)
                {
                    return ($this->adapters)();
                }
            };
            $di = new \Pimple\Container();
            $di['db'] = $db;
            $di['tools'] = new class {
                public function generatePassword(int $length): string
                {
                    return str_repeat('x', $length);
                }
            };
            $di['mod_service'] = static fn (string $name): object => match (strtolower($name)) {
                'order' => new class($order, $service) {
                    public function __construct(private \Model_ClientOrder $order, private Model_ServiceDomain $service)
                    {
                    }

                    public function getServiceOrder(object $model): \Model_ClientOrder
                    {
                        return $this->order;
                    }

                    public function getOrderService(object $order): Model_ServiceDomain
                    {
                        return $this->service;
                    }
                },
                'client' => new class {
                    public function resolveDocumentNumber(object $client): ?string
                    {
                        return null;
                    }
                },
            };
            $core->setDi($di);
            $item = new HostRenewal($core, $order, $service, $whenExecuted ?? static function (): void {});
            $db->item = $item;

            return [$item, $enom, (object) ['log' => $log, 'adapter' => $adapters]];
        }

        private function hours(int $hours): void
        {
            $this->now += $hours * 3600;
        }

        /**
         * @return array<string, array{0: string}>
         */
        public static function localSteps(): array
        {
            return [
                'syncWhois cannot read Enom' => ['sync'],
                'storing the service fails' => ['service'],
                'saving the renewed order fails' => ['order'],
                'marking the invoice item executed fails' => ['executed'],
            ];
        }

        /**
         * @dataProvider localSteps
         */
        #[\PHPUnit\Framework\Attributes\DataProvider('localSteps')]
        public function testALocalFailureAfterEnomRenewedNeverSendsASecondExtend(string $step): void
        {
            [$item, $enom] = $this->host();
            if ($step === 'sync') {
                // The GetDomainInfo after Extend is the one syncWhois sends.
                $enom->during['Extend'] = static function () use ($enom): void {
                    $enom->next['GetDomainInfo'] = ['THROW Connection reset by peer'];
                };
            } else {
                $item->fail = $step;
            }

            self::assertFalse($item->run(), 'the first run should fail at ' . $step);
            self::assertSame(1, $enom->extends);

            // Cron tries again, then an admin requeues the failed item more than 24 hours later.
            for ($run = 0; $run < 3; ++$run) {
                $this->hours(1);
                $item->run();
            }
            $this->hours(25);
            $item->requeue();
            $item->run();
            $this->hours(48);
            $item->requeue();
            $item->run();

            self::assertSame(1, $enom->extends, 'a second paid Extend was sent after ' . $step . ' failed');
            self::assertSame('2027-11-06', $enom->day());
        }

        public function testWhenOnlyTheEnomLookupFailedTheRetryCompletesWithoutExtend(): void
        {
            [$item, $enom] = $this->host();
            $enom->during['Extend'] = static function () use ($enom): void {
                $enom->next['GetDomainInfo'] = ['THROW Connection reset by peer'];
            };
            self::assertFalse($item->run());
            $this->hours(25);

            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(1, $enom->extends);
            self::assertSame('2027-11-06', substr((string) $item->service->expires_at, 0, 10));
        }

        public function testWhenTheServiceWasNotStoredTheRetryCompletesWithoutExtend(): void
        {
            [$item, $enom] = $this->host();
            $item->fail = 'service';
            self::assertFalse($item->run());
            self::assertSame('2026-11-06 19:34:00', $item->service->expires_at);
            $this->hours(30);

            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(1, $enom->extends);
        }

        public function testAFailureAfterTheServiceWasStoredStopsForManualReconciliation(): void
        {
            [$item, $enom, $ctx] = $this->host();
            $item->fail = 'executed';
            self::assertFalse($item->run());
            $this->hours(26);

            self::assertFalse($item->run());
            self::assertSame(1, $enom->extends);
            self::assertStringContainsString('not recorded that renewal as complete', end($item->errors));
            self::assertStringContainsString('was not sent again', end($item->errors));
            $logged = implode("\n", $ctx->log->errors);
            self::assertStringContainsString('order=5001', $logged);
            self::assertStringNotContainsString('fixture-pass', $logged);
        }

        public function testTwoWorkersRunningTheSameItemSendOneExtend(): void
        {
            [$item, $enom, $ctx] = $this->host();
            $second = null;
            $enom->during['Extend'] = static function () use ($ctx, $item, &$second): void {
                $domain = enom_test_domain();
                $domain->setRegistrationPeriod(1);
                $domain->setExpirationTime((int) strtotime($item->service->expires_at . ' UTC'));
                try {
                    ($ctx->adapter)()->renewDomain($domain);
                    $second = 'renewed';
                } catch (Registrar_Exception $e) {
                    $second = $e->getMessage();
                }
            };

            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(1, $enom->extends);
            self::assertStringContainsString('was not sent again', (string) $second);
        }

        public function testANewRenewalIsSentOnceTheHostConfirmsTheFirst(): void
        {
            [$item, $enom, $ctx] = $this->host(static function (HostRenewal $done) use (&$ctx): void {
                $domain = enom_test_domain();
                $domain->setExpirationTime((int) strtotime($done->service->expires_at . ' UTC'));
                ($ctx->adapter)()->confirmRenewalRecorded($domain);
            });
            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(1, $enom->extends);

            // The next year's invoice, paid early, two days later.
            $this->hours(48);
            $item->status = 'pending_payment';
            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(2, $enom->extends);
            self::assertSame('2028-11-06', $enom->day());
        }

        public function testWithoutTheHostConfirmationANewRenewalWaitsThirtyDays(): void
        {
            [$item, $enom] = $this->host();
            self::assertTrue($item->run(), implode(' | ', $item->errors));

            $this->hours(48);
            $item->status = 'pending_payment';
            self::assertFalse($item->run());
            self::assertSame(1, $enom->extends);

            $this->hours(31 * 24);
            $item->status = 'pending_payment';
            $item->attempts = 0;
            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(2, $enom->extends);
        }

        public function testATransportErrorAfterTheChargeIsReconciledAndNotResent(): void
        {
            [$item, $enom] = $this->host();
            $enom->next['Extend'] = ['THROW Operation timed out after the charge'];

            self::assertFalse($item->run());
            self::assertSame(1, $enom->extends);
            $this->hours(25);
            self::assertTrue($item->run(), implode(' | ', $item->errors));
            $this->hours(25);
            $item->status = 'pending_payment';
            self::assertFalse($item->run());
            self::assertSame(1, $enom->extends);
        }

        public function testAnExtendThatEnomRefusedCanBePaidAgain(): void
        {
            [$item, $enom] = $this->host();
            $enom->next['Extend'] = ["ErrCount=1\nErr1=Insufficient funds\n"];

            self::assertFalse($item->run());
            self::assertSame(0, $enom->extends);
            $this->hours(1);
            self::assertTrue($item->run(), implode(' | ', $item->errors));
            self::assertSame(1, $enom->extends);
        }

        public function testTheRecordKeepsTheEnomOrderAndTargetWithoutCredentials(): void
        {
            [$item] = $this->host();
            $item->fail = 'executed';
            $item->run();

            $raw = (string) file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'enom-paid-pending.json');
            $record = array_values(json_decode($raw, true)['records'])[0];
            self::assertSame('remote_confirmed', $record['state']);
            self::assertSame('5001', $record['order_id']);
            self::assertSame('2026-11-06', $record['expiry_before']);
            self::assertSame('2027-11-06', $record['target']);
            self::assertSame(gmdate('c', $this->now), $record['confirmed_at']);
            self::assertStringNotContainsString('fixture-pass', $raw);
            self::assertStringNotContainsString('fixture-user', $raw);
        }
    }
}
