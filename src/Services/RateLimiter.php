<?php

declare(strict_types=1);

namespace DreamFactory\Core\AI\Services;

use DreamFactory\Core\AI\Exceptions\AiProviderException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use Illuminate\Support\Facades\Cache;

/**
 * Per-service rate limiting for AI requests using Laravel's Cache.
 *
 * Configured via the connection's `rate_limit_rpm` config value (the
 * ai_connection_config column the admin UI edits). The counter is per
 * connection: every caller of the service shares it. A value of 0 or
 * blank (default) means unlimited.
 */
class RateLimiter
{
    /** The AiConnectionConfig column that holds the per-minute limit. */
    public const CONFIG_KEY = 'rate_limit_rpm';

    /**
     * Check the rate limit for a service and throw if exceeded.
     *
     * @throws AiProviderException with HTTP 429 when the limit is exceeded
     */
    public static function check(int $serviceId, string $providerName): void
    {
        $limit = (int) self::getServiceLimit($serviceId);
        $key = "ai_rate_limit:{$serviceId}";
        $current = (int) Cache::get($key, 0);

        if (!self::shouldAllow($current, $limit)) {
            throw AiProviderException::rateLimited($providerName, 60);
        }

        if ($limit <= 0) {
            return; // Unlimited — don't bother touching the cache.
        }

        // Increment the counter; set expiry to 60 seconds on first hit
        if ($current === 0) {
            Cache::put($key, 1, 60);
        } else {
            Cache::increment($key);
        }
    }

    /**
     * REST entry point: check the limit and refuse with HTTP 429.
     *
     * check() throws an AiProviderException, which DF's REST error handler
     * does not know and answers with HTTP 500. The service resources call
     * this instead; the OpenAI-compatible controller keeps calling check()
     * because it shapes its own error body. Mirrors BudgetEnforcer::enforce().
     *
     * @throws TooManyRequestsException
     */
    public static function enforce(int $serviceId, string $providerName): void
    {
        try {
            self::check($serviceId, $providerName);
        } catch (AiProviderException $e) {
            throw new TooManyRequestsException($e->getMessage());
        }
    }

    /**
     * Pure decision helper: given a snapshot of the per-minute counter and the
     * configured limit, should this request be allowed through?
     *
     * - A limit of 0 or negative means "unlimited" — always allow.
     * - Otherwise allow if `current < limit`. The boundary is exclusive: at
     *   exactly the limit, the next request is rejected (so 60 rpm permits
     *   exactly 60 requests in a minute, not 61).
     */
    public static function shouldAllow(int $current, int $limit): bool
    {
        if ($limit <= 0) {
            return true;
        }
        return $current < $limit;
    }

    /**
     * Get the rate limit for a service from its config.
     */
    private static function getServiceLimit(int $serviceId): int
    {
        $service = \ServiceManager::getServiceById($serviceId);

        if (!$service) {
            return 0;
        }

        return self::limitFromConfig((array) $service->getConfig());
    }

    /**
     * Read the per-minute limit out of a connection's config array.
     * Missing or null values mean unlimited (0).
     */
    public static function limitFromConfig(array $config): int
    {
        return (int) ($config[self::CONFIG_KEY] ?? 0);
    }
}
