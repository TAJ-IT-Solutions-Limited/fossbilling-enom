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

namespace {
    use PHPUnit\Framework\TestCase;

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

    /**
     * The registrar API output of the real FOSSBilling 0.8.9 Servicedomain service.
     */
    final class CoreSecretFieldsTest extends TestCase
    {
        private const CORE = __DIR__ . '/fossbilling-0.8.9/core/Servicedomain/Service.php';

        private const CORE_SHA256 = 'ecb702e286b8346052b5e4f8b337ef7dcac039be67813bc856bcf69b57da9f51';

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
        }

        public function testRegistrarGetDoesNotReturnTheToken(): void
        {
            $model = new Model_TldRegistrar();
            $model->id = 7;
            $model->name = 'Enom';
            $model->registrar = 'Enom';
            $model->test_mode = 0;
            $model->config = json_encode([
                'uid' => 'fixture-user',
                'pw' => 'fixture-pass',
                'end_user_ip' => '203.0.113.10',
            ], JSON_THROW_ON_ERROR);

            $api = (new \Box\Mod\Servicedomain\Service())->registrarToApiArray($model);

            $this->assertSame(['api_token', 'pw'], $api['secret_fields']);
            $this->assertNull($api['config']['pw']);
            $this->assertTrue($api['config']['pw_set']);
            $this->assertNull($api['config']['api_token'] ?? null);
            $this->assertFalse($api['config']['api_token_set'] ?? true);
            $this->assertSame('fixture-user', $api['config']['uid']);
            $this->assertStringNotContainsString('fixture-pass', json_encode($api, JSON_THROW_ON_ERROR));
        }

        public function testAnEmptyTokenIsReportedAsNotSet(): void
        {
            $model = new Model_TldRegistrar();
            $model->id = 8;
            $model->name = 'Enom';
            $model->registrar = 'Enom';
            $model->config = json_encode(['uid' => 'fixture-user', 'pw' => ''], JSON_THROW_ON_ERROR);

            $api = (new \Box\Mod\Servicedomain\Service())->registrarToApiArray($model);

            $this->assertNull($api['config']['pw']);
            $this->assertFalse($api['config']['pw_set']);
        }

        public function testTheTokenFieldIsDeclaredSecretInTheForm(): void
        {
            $form = Registrar_Adapter_Enom::getConfig()['form'];
            $this->assertTrue($form['api_token'][1]['secret']);
            $this->assertTrue($form['pw'][1]['secret']);
        }
    }
}
