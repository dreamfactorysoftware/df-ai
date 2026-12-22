<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Tests\Unit\Statistics;

use DreamFactory\Core\AI\Resources\DataChatResource;
use DreamFactory\Core\AI\Utility\RequestStatistics;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Testing\TestCase;
use DreamFactory\Core\Utility\TraceId;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;

/**
 * Request statistics markers of the AI gateway and the Data Chat tool calls.
 */
class RequestStatisticsTest extends TestCase
{
    private array $server = [];

    public function stage()
    {
        // no database needed
    }

    public function setUp(): void
    {
        if (!class_exists(StatContext::class)) {
            $this->markTestSkipped('The installed df-core has no request statistics.');
        }
        parent::setUp();
        $this->server = $_SERVER;
        unset($_SERVER['SERVER_PORT']);
        config([
            'app.url'                      => 'http://df.test',
            'df.stats.internal_base_url'   => '',
            'mcp.daemon.internal_base_url' => null,
            'mcp.system_daemon.base_url'   => null,
        ]);
        $this->resetStatics();
    }

    public function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            $_SERVER = $this->server;
            $this->resetStatics();
        }
        parent::tearDown();
    }

    private function resetStatics(): void
    {
        Config::reset();
        StatContext::reset();
        InternalHop::reset();
        TraceId::reset();
    }

    private function inbound(array $headers): Request
    {
        $r = Request::create('/api/v2/db/_table/t');
        foreach ($headers as $k => $v) {
            $r->headers->set($k, $v);
        }

        return $r;
    }

    public function testGatewayServiceRecordsTheServiceAndMarksItReached(): void
    {
        RequestStatistics::gatewayService(7, 'claude');

        $snap = StatContext::snapshot();
        $this->assertSame([7, 'claude', '', ''], $snap['entry']);
        $this->assertTrue($snap['reached']);
        $this->assertNull($snap['stop']);
    }

    public function testGatewayReachedRecordsNoService(): void
    {
        RequestStatistics::gatewayReached();

        $snap = StatContext::snapshot();
        $this->assertNull($snap['entry']);
        $this->assertTrue($snap['reached']);
    }

    public function testStopKeepsTheFirstPlace(): void
    {
        RequestStatistics::stop('access');
        RequestStatistics::stop('limit');

        $snap = StatContext::snapshot();
        $this->assertSame('access', $snap['stop']);
        $this->assertFalse($snap['reached']);
    }

    public function testInternalCallHeadersForThisServer(): void
    {
        $h = RequestStatistics::internalCallHeaders('data_chat', 'http://df.test/api/v2/db/_table/t', 5);

        $this->assertArrayHasKey(TraceId::HEADER, $h);
        $this->assertArrayHasKey(InternalHop::HEADER, $h);
        $this->assertSame(['data_chat', 5], InternalHop::verify($this->inbound($h)));
        $this->assertNotSame('', StatContext::snapshot()['trace8']);
    }

    public function testInternalCallHeadersForAnotherHostCarryOnlyTheTrace(): void
    {
        $h = RequestStatistics::internalCallHeaders('data_chat', 'http://other.example/api/v2/db/_table/t', 5);

        $this->assertArrayHasKey(TraceId::HEADER, $h);
        $this->assertArrayNotHasKey(InternalHop::HEADER, $h);
        $this->assertSame(LineFormat::HOP_UNTRUSTED_BASE, StatContext::snapshot()['flags'] & LineFormat::HOP_UNTRUSTED_BASE);
    }

    /** Runs DataChatResource::callDreamFactoryApi against a mock client and returns the sent requests. */
    private function dataChatCall(string $baseUrl, int $calls = 1): array
    {
        $history = [];
        $mock = new MockHandler(array_map(fn () => new Response(200, [], '{"resource":[]}'), range(1, $calls)));
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client([
            'handler' => $stack,
            'headers' => ['X-DreamFactory-Session-Token' => 'tok', 'X-DreamFactory-API-Key' => 'key'],
        ]);

        $resource = (new \ReflectionClass(DataChatResource::class))->newInstanceWithoutConstructor();
        $call = new \ReflectionMethod(DataChatResource::class, 'callDreamFactoryApi');
        for ($i = 0; $i < $calls; $i++) {
            $call->invoke($resource, ['client' => $client, 'baseUrl' => $baseUrl], 'db', 'get_table_data',
                ['tableName' => 'orders', 'limit' => 5]);
        }

        return array_map(fn ($t) => $t['request'], $history);
    }

    public function testDataChatToolCallsCarryTheInternalCallHeaderEachTime(): void
    {
        $sent = $this->dataChatCall('http://df.test/api/v2', 2);

        $this->assertCount(2, $sent);
        foreach ($sent as $req) {
            $this->assertSame('tok', $req->getHeaderLine('X-DreamFactory-Session-Token'), 'client headers kept');
            $this->assertSame('key', $req->getHeaderLine('X-DreamFactory-API-Key'));
            $hop = $req->getHeaderLine(InternalHop::HEADER);
            $this->assertMatchesRegularExpression('/^v1\.\d+\.data_chat\.0\.[A-Za-z0-9_-]{22}$/', $hop);
            $inbound = $this->inbound([
                InternalHop::HEADER => $hop,
                TraceId::HEADER     => $req->getHeaderLine(TraceId::HEADER),
            ]);
            $this->assertSame(['data_chat', 0], InternalHop::verify($inbound));
        }
    }

    public function testDataChatToolCallsToAnotherHostCarryNoInternalCallHeader(): void
    {
        $sent = $this->dataChatCall('http://other.example/api/v2');

        $this->assertCount(1, $sent);
        $this->assertSame('', $sent[0]->getHeaderLine(InternalHop::HEADER));
        $this->assertNotSame('', $sent[0]->getHeaderLine(TraceId::HEADER));
        $this->assertSame('tok', $sent[0]->getHeaderLine('X-DreamFactory-Session-Token'));
    }

    public function testGatewayMarkersSitAfterTheAccessAndLimitChecks(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Http/Controllers/OpenAiCompatController.php');
        $chat = substr($src, strpos($src, 'function chatCompletions'), strpos($src, 'function listModels') - strpos($src, 'function chatCompletions'));
        $models = substr($src, strpos($src, 'function listModels'), strpos($src, 'function syncResponse') - strpos($src, 'function listModels'));

        $access = strpos($chat, "RequestStatistics::stop('access')");
        $limit = strpos($chat, "RequestStatistics::stop('limit')");
        $service = strpos($chat, 'RequestStatistics::gatewayService($serviceId');
        $this->assertNotFalse($access);
        $this->assertNotFalse($limit);
        $this->assertNotFalse($service);
        $this->assertGreaterThan(strpos($chat, 'catch (ForbiddenException'), $access);
        $this->assertGreaterThan(strpos($chat, 'BudgetEnforcer::checkSession'), $limit);
        $this->assertGreaterThan($limit, $service);
        $this->assertLessThan(strpos($chat, 'streamResponse('), $service);
        $this->assertStringContainsString('RequestStatistics::gatewayReached()', $models);
    }
}
