<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Tests\Unit\Models;

use DreamFactory\Core\AI\Models\AiConnectionConfig;
use DreamFactory\Core\Exceptions\BadRequestException;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** The logging, audit and fallback settings are stored and read back through the service config API. */
class AiConnectionConfigTest extends TestCase
{
    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not loaded.');
        }
        $this->previousContainer = Container::getInstance();

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setEventDispatcher(new Dispatcher());
        $capsule->setAsGlobal();
        Model::clearBootedModels();
        $capsule->bootEloquent();

        $container = new Container();
        $container->instance('encrypter', new Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        // df-core uses the global alias the application registers.
        if (!class_exists('Crypt')) {
            class_alias(Crypt::class, 'Crypt');
        }

        Capsule::schema()->create('ai_connection_config', function (Blueprint $table) {
            $table->integer('service_id')->primary();
            $table->string('provider', 50)->nullable();
            $table->string('base_url', 500)->nullable();
            $table->boolean('prompt_logging_enabled')->default(false);
            $table->boolean('prompt_redact_pii')->default(true);
            $table->json('prompt_redaction_rules')->nullable();
            $table->unsignedInteger('prompt_log_retention_days')->nullable();
            $table->string('audit_webhook_url', 1024)->nullable();
            $table->string('audit_webhook_format', 32)->nullable();
            $table->string('audit_webhook_auth_header', 1024)->nullable();
            $table->boolean('audit_file_sink_enabled')->default(false);
            $table->json('fallback_service_ids')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousContainer);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function testLoggingAuditAndFallbackSettingsAreSaved(): void
    {
        AiConnectionConfig::storeConfig(4, [
            'provider'                  => 'openai',
            'prompt_logging_enabled'    => true,
            'prompt_redact_pii'         => false,
            'prompt_redaction_rules'    => '[{"pattern":"/ACCT-[0-9]+/","label":"ACCOUNT"}]',
            'prompt_log_retention_days' => 7,
            'audit_webhook_url'         => 'https://siem.example.com/in',
            'audit_webhook_format'      => 'splunk_hec',
            'audit_webhook_auth_header' => 'Splunk abc',
            'audit_file_sink_enabled'   => true,
            'fallback_service_ids'      => [12, 15],
        ]);

        $config = AiConnectionConfig::getConfig(4);
        $this->assertTrue($config['prompt_logging_enabled']);
        $this->assertFalse($config['prompt_redact_pii']);
        $this->assertSame('[{"pattern":"/ACCT-[0-9]+/","label":"ACCOUNT"}]', $config['prompt_redaction_rules']);
        $this->assertSame(7, $config['prompt_log_retention_days']);
        $this->assertSame('https://siem.example.com/in', $config['audit_webhook_url']);
        $this->assertSame('splunk_hec', $config['audit_webhook_format']);
        $this->assertTrue($config['audit_file_sink_enabled']);
        $this->assertSame('[12,15]', $config['fallback_service_ids']);

        // The credential is masked on read, encrypted at rest, and kept when the mask is sent back.
        $this->assertSame('**********', $config['audit_webhook_auth_header']);
        AiConnectionConfig::storeConfig(4, ['audit_webhook_auth_header' => '**********']);
        $this->assertStringNotContainsString('Splunk', Capsule::table('ai_connection_config')->value('audit_webhook_auth_header'));
        $model = AiConnectionConfig::whereServiceId(4)->first();
        $model->protectedView = false;
        $this->assertSame('Splunk abc', $model->audit_webhook_auth_header);
    }

    public function testBlankFormValuesKeepTheDefaults(): void
    {
        AiConnectionConfig::storeConfig(4, [
            'provider'                  => 'openai',
            'prompt_logging_enabled'    => null,
            'prompt_redact_pii'         => null,
            'prompt_redaction_rules'    => '',
            'prompt_log_retention_days' => '',
            'audit_file_sink_enabled'   => '',
            'fallback_service_ids'      => '',
        ]);

        $row = (array) Capsule::table('ai_connection_config')->first();
        $this->assertSame([0, 1, 0], [(int) $row['prompt_logging_enabled'], (int) $row['prompt_redact_pii'], (int) $row['audit_file_sink_enabled']]);
        foreach (['prompt_redaction_rules', 'prompt_log_retention_days', 'fallback_service_ids'] as $name) {
            $this->assertNull($row[$name], $name);
        }
    }

    public function testMalformedJsonSettingsAreRefused(): void
    {
        foreach (['prompt_redaction_rules' => '[{"pattern"', 'fallback_service_ids' => '12'] as $name => $value) {
            try {
                AiConnectionConfig::storeConfig(4, ['provider' => 'openai', $name => $value]);
                $this->fail("$name was accepted");
            } catch (BadRequestException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    public function testUnusableSettingsAreRefused(): void
    {
        $normalize = new \ReflectionMethod(AiConnectionConfig::class, 'normalizeLoggingSettings');
        $bad = [
            ['prompt_redaction_rules' => [['pattern' => 'ACCT-[0-9]+']]], ['prompt_redaction_rules' => [['replacement' => 'x']]],
            ['prompt_log_retention_days' => -1], ['prompt_log_retention_days' => 'abc'],
            ['audit_webhook_url' => 'ftp://x'], ['audit_webhook_format' => 'nope'], ['fallback_service_ids' => ['x']],
        ];
        foreach ($bad as $attributes) {
            $config = (new AiConnectionConfig())->setRawAttributes($attributes);
            try {
                $normalize->invoke($config);
                $this->fail(json_encode($attributes) . ' was accepted');
            } catch (BadRequestException $e) {
                $this->assertStringContainsString(array_key_first($attributes), $e->getMessage());
            }
        }
        $normalize->invoke((new AiConnectionConfig())->setRawAttributes([
            'prompt_redaction_rules' => [['pattern' => '/ACCT-[0-9]+/']], 'prompt_log_retention_days' => '0',
            'audit_webhook_url' => 'https://siem.example.com/x', 'audit_webhook_format' => 'ecs', 'fallback_service_ids' => [3],
        ]));
    }

    public function testMigrationEncryptsAStoredHeaderOnce(): void
    {
        Capsule::table('ai_connection_config')->insert(['service_id' => 4, 'audit_webhook_auth_header' => 'Splunk abc']);
        $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_16_000001_encrypt_ai_connection_audit_webhook_auth_header.php';

        $migration->up();
        $migration->up();
        $this->assertSame('Splunk abc', Crypt::decrypt(Capsule::table('ai_connection_config')->value('audit_webhook_auth_header')));

        $migration->down();
        $this->assertSame('Splunk abc', Capsule::table('ai_connection_config')->value('audit_webhook_auth_header'));
    }
}
