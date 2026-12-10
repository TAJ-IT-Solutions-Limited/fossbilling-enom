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
     * fossbilling-enom-04: Enom's nameserver set replaces the old one; a reply without DNS data
     * leaves the old set alone.
     */
    final class NameserverSyncTest extends TestCase
    {
        private const CORE = __DIR__ . '/fossbilling-0.8.9/core/Servicedomain/Service.php';

        private static function adapter(FakeEnomClient $client): Registrar_Adapter_Enom
        {
            $adapter = new Registrar_Adapter_Enom(['uid' => 'fixture-user', 'pw' => 'fixture-pass', 'end_user_ip' => '203.0.113.10']);
            $adapter->setHttpClient($client);
            $adapter->setLog(new CapturingBoxLog());

            return $adapter;
        }

        private static function withFour(): Registrar_Domain
        {
            $domain = enom_test_domain();
            $domain->setNs1('old1.example.net');
            $domain->setNs2('old2.example.net');
            $domain->setNs3('old3.example.net');
            $domain->setNs4('old4.example.net');

            return $domain;
        }

        /**
         * @param list<string>|null $hosts null for a reply without a services block
         */
        private static function info(?array $hosts): string
        {
            $info = enom_fixture('getdomaininfo.xml');
            $start = (int) strpos($info, '<services>');
            $block = substr($info, $start, (int) strpos($info, '</services>') + strlen('</services>') - $start);
            if ($hosts === null) {
                return str_replace($block, '', $info);
            }
            $dns = implode('', array_map(static fn (string $h): string => '<dns>' . $h . '</dns>', $hosts));

            return str_replace($block, '<services><entry name="dnsserver"><configuration changable="0" type="dns">' . $dns . '</configuration></entry></services>', $info);
        }

        /**
         * @return list<?string>
         */
        private static function slots(Registrar_Domain $domain): array
        {
            return [$domain->getNs1(), $domain->getNs2(), $domain->getNs3(), $domain->getNs4()];
        }

        public function testTwoNewNameserversReplaceFourOldOnes(): void
        {
            $domain = self::withFour();
            self::adapter(new FakeEnomClient(enom_domain_details_bodies(self::info(['ns1.new.example', 'ns2.new.example']))))->getDomainDetails($domain);

            self::assertSame(['ns1.new.example', 'ns2.new.example', null, null], self::slots($domain));
        }

        public function testThreeReplaceFourAndFiveKeepTheFirstFour(): void
        {
            $domain = self::withFour();
            self::adapter(new FakeEnomClient(enom_domain_details_bodies(self::info(['a.example', 'b.example', 'c.example']))))->getDomainDetails($domain);
            self::assertSame(['a.example', 'b.example', 'c.example', null], self::slots($domain));

            $domain = self::withFour();
            self::adapter(new FakeEnomClient(enom_domain_details_bodies(self::info(['a.example', 'b.example', 'c.example', 'd.example', 'e.example']))))->getDomainDetails($domain);
            self::assertSame(['a.example', 'b.example', 'c.example', 'd.example'], self::slots($domain));
        }

        public function testTheTextReplyReplacesTheSetToo(): void
        {
            $domain = self::withFour();
            self::adapter(new FakeEnomClient(enom_domain_details_bodies("ErrCount=0\nDone=true\nNS1=t1.example\nNS2=t2.example\n")))->getDomainDetails($domain);

            self::assertSame(['t1.example', 't2.example', null, null], self::slots($domain));
        }

        public function testMissingOrEmptyDnsDataKeepsTheOldSet(): void
        {
            foreach (['no services block' => self::info(null), 'a dnsserver entry without hosts' => self::info([]), 'one host only' => self::info(['only.example'])] as $case => $reply) {
                $domain = self::withFour();
                self::adapter(new FakeEnomClient(enom_domain_details_bodies($reply)))->getDomainDetails($domain);

                self::assertSame(['old1.example.net', 'old2.example.net', 'old3.example.net', 'old4.example.net'], self::slots($domain), $case);
            }
        }

        public function testTheHostStoresTheReplacedSetWhenItSyncs(): void
        {
            if (\PHP_VERSION_ID < 80300) {
                $this->markTestSkipped('FOSSBilling 0.8.9 needs PHP 8.3');
            }
            if (!defined('PATH_LIBRARY')) {
                define('PATH_LIBRARY', dirname(__DIR__) . '/src/library');
            }
            require_once self::CORE;
            date_default_timezone_set('UTC');

            $model = new Model_ServiceDomain();
            foreach (['id' => 3, 'client_id' => 9, 'tld_registrar_id' => 1, 'sld' => 'example', 'tld' => '.com', 'period' => 1, 'locked' => 1, 'transfer_code' => null, 'expires_at' => '2026-11-06 19:34:00',
                'ns1' => 'old1.example.net', 'ns2' => 'old2.example.net', 'ns3' => 'old3.example.net', 'ns4' => 'old4.example.net'] as $field => $value) {
                $model->{$field} = $value;
            }
            foreach (['contact_email', 'contact_first_name', 'contact_last_name', 'contact_city', 'contact_postcode', 'contact_country', 'contact_state', 'contact_phone', 'contact_phone_cc', 'contact_company', 'contact_address1', 'contact_address2'] as $field) {
                $model->{$field} = null;
            }
            $order = new \Model_ClientOrder();
            $db = new class {
                /** @var list<string> */
                public array $stored = [];

                public function load(string $model, mixed $id): object
                {
                    return $model === 'TldRegistrar' ? new Model_TldRegistrar() : (object) ['email' => 'ada@example.com', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'city' => 'Abu Dhabi', 'postcode' => '00001', 'country' => 'AE', 'state' => 'AZ', 'phone' => '500000000', 'phone_cc' => '971', 'company' => '', 'address_1' => '1 Example Road', 'address_2' => '', 'birthday' => '', 'company_number' => ''];
                }

                public function store(object $model): int
                {
                    $this->stored[] = (string) $model->details;

                    return 3;
                }
            };
            $adapter = self::adapter(new FakeEnomClient(enom_domain_details_bodies(self::info(['ns1.new.example', 'ns2.new.example']))));
            $core = new class($adapter) extends \Box\Mod\Servicedomain\Service {
                public function __construct(private readonly Registrar_Adapter_Enom $adapter)
                {
                    parent::__construct();
                }

                public function registrarGetRegistrarAdapter(\Model_TldRegistrar $r, ?\Model_ClientOrder $order = null)
                {
                    return $this->adapter;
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
                'order' => new class($order) {
                    public function __construct(private \Model_ClientOrder $order)
                    {
                    }

                    public function getServiceOrder(object $model): \Model_ClientOrder
                    {
                        return $this->order;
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

            $core->synchronizeDomain($model);

            self::assertCount(1, $db->stored);
            $stored = unserialize($db->stored[0], ['allowed_classes' => [Registrar_Domain::class, Registrar_Domain_Contact::class]]);
            self::assertInstanceOf(Registrar_Domain::class, $stored);
            self::assertSame(['ns1.new.example', 'ns2.new.example', null, null], self::slots($stored));
        }
    }
}
