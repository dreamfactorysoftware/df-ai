<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Tests\Unit\Statistics;

use DreamFactory\Core\AI\Utility\RequestStatistics;
use PHPUnit\Framework\TestCase;

/**
 * With a df-core that has no request statistics the markers do nothing and add no headers.
 */
class RequestStatisticsWithoutCoreTest extends TestCase
{
    protected function setUp(): void
    {
        if (class_exists('DreamFactory\Core\Statistics\StatContext')) {
            $this->markTestSkipped('The installed df-core has request statistics.');
        }
    }

    public function testMarkersAreNoOps(): void
    {
        RequestStatistics::gatewayService(7, 'claude');
        RequestStatistics::gatewayReached();
        RequestStatistics::stop('access');

        $this->assertSame([], RequestStatistics::internalCallHeaders('data_chat', 'http://localhost/api/v2/db', 5));
    }
}
