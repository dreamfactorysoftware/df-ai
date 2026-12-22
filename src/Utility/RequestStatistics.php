<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Utility;

use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\StatContext;

/**
 * Markers for request statistics (request statistics for administrators and licence reports).
 *
 * Each method is a no-op when the installed df-core does not provide the statistics classes, and none of them
 * throws, so the AI endpoints behave the same with or without them.
 */
final class RequestStatistics
{
    /** The AI gateway request reached the AI Connection $serviceId. */
    public static function gatewayService(int $serviceId, string $serviceName = ''): void
    {
        if (!class_exists(StatContext::class)) {
            return;
        }
        try {
            StatContext::service($serviceId, $serviceName);
        } catch (\Throwable $e) {
        }
    }

    /** The AI gateway request was handled without a single AI Connection (model listing). */
    public static function gatewayReached(): void
    {
        if (!class_exists(StatContext::class)) {
            return;
        }
        try {
            StatContext::reached();
        } catch (\Throwable $e) {
        }
    }

    /** The request was rejected before it reached a service: 'access' or 'limit'. */
    public static function stop(string $where): void
    {
        if (!class_exists(StatContext::class)) {
            return;
        }
        try {
            StatContext::stop($where);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Headers for a call this server makes to its own API on behalf of the current request, so the call is
     * recorded as part of that request. Empty when the statistics classes are not installed.
     *
     * @return array<string,string>
     */
    public static function internalCallHeaders(string $origin, string $url, int $serviceId = 0): array
    {
        if (!class_exists(InternalHop::class)) {
            return [];
        }
        try {
            return InternalHop::headersFor($origin, $url, $serviceId);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
