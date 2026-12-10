<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Tests\Unit\Services;

use DreamFactory\Core\AI\Exceptions\AiProviderException;
use DreamFactory\Core\AI\Services\RateLimiter;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * check() against a real (array) cache and a stubbed ServiceManager holding
 * the connection config exactly as AiConnectionConfig stores it.
 */
class RateLimiterCheckTest extends TestCase
{
    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();

        // RateLimiter resolves the service through the application's global alias.
        if (!class_exists('ServiceManager', false)) {
            class_alias(RateLimiterServiceManagerStub::class, 'ServiceManager');
        }
        if (!is_a('ServiceManager', RateLimiterServiceManagerStub::class, true)) {
            $this->markTestSkipped('A real ServiceManager alias is loaded in this process.');
        }
        RateLimiterServiceManagerStub::$configs = [];

        $this->previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('cache', new Repository(new ArrayStore()));
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousContainer);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function testConnectionLimitIsEnforced(): void
    {
        // Regression: rate_limit_rpm=2 used to let every call through,
        // because the limiter read a key no connection config has.
        RateLimiterServiceManagerStub::$configs[11] = ['provider' => 'openai', 'rate_limit_rpm' => 2];

        RateLimiter::check(11, 'openai');
        RateLimiter::check(11, 'openai');

        try {
            RateLimiter::check(11, 'openai');
            $this->fail('The third call in the minute must be refused.');
        } catch (AiProviderException $e) {
            $this->assertSame(429, $e->getHttpStatus());
            $this->assertSame(60, $e->getRetryAfterSeconds());
        }
    }

    public function testConnectionsCountSeparately(): void
    {
        RateLimiterServiceManagerStub::$configs[11] = ['rate_limit_rpm' => 1];
        RateLimiterServiceManagerStub::$configs[12] = ['rate_limit_rpm' => 1];

        RateLimiter::check(11, 'openai');
        RateLimiter::check(12, 'openai');
        $this->expectException(AiProviderException::class);
        RateLimiter::check(11, 'openai');
    }

    public function testBlankLimitIsUnlimited(): void
    {
        RateLimiterServiceManagerStub::$configs[11] = ['rate_limit_rpm' => null];

        for ($i = 0; $i < 100; $i++) {
            RateLimiter::check(11, 'openai');
        }
        $this->addToAssertionCount(1);
    }

    public function testEnforceRefusesWithHttp429(): void
    {
        // DF answers an unknown exception type with HTTP 500; the REST
        // resources need a RestException carrying 429.
        RateLimiterServiceManagerStub::$configs[11] = ['rate_limit_rpm' => 1];

        RateLimiter::enforce(11, 'openai');
        try {
            RateLimiter::enforce(11, 'openai');
            $this->fail('The second call in the minute must be refused.');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertStringContainsString('rate limited', $e->getMessage());
        }
    }

    public function testServiceResourcesUseEnforce(): void
    {
        foreach (['Chat', 'Completion', 'DataChat', 'Embeddings'] as $name) {
            $source = file_get_contents(__DIR__ . "/../../../src/Resources/{$name}Resource.php");
            $this->assertStringContainsString('RateLimiter::enforce(', $source, "{$name}Resource");
            $this->assertStringNotContainsString('RateLimiter::check(', $source, "{$name}Resource");
        }
    }
}

/** Stands in for the \ServiceManager facade: returns services with a fixed config. */
final class RateLimiterServiceManagerStub
{
    /** @var array<int, array<string, mixed>> */
    public static array $configs = [];

    public static function getServiceById(int $id): ?object
    {
        if (!array_key_exists($id, self::$configs)) {
            return null;
        }
        return new class(self::$configs[$id]) {
            public function __construct(private array $config)
            {
            }

            public function getConfig($key = null, $default = null)
            {
                return $key === null ? $this->config : ($this->config[$key] ?? $default);
            }
        };
    }
}
