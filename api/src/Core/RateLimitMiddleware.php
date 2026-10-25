<?php

namespace App\Core;

/**
 * RateLimitMiddleware — enforces rate limits on endpoints.
 *
 * Checks the request against a configured rate limit and returns 429 Too Many
 * Requests if exceeded. Uses the client's IP address as the identifier.
 *
 * Usage in routes.php:
 *   $limiter = new RateLimitMiddleware('login', 5, 300);
 *   $router->post('/api/auth/login', [AuthController::class, 'login'], [$limiter]);
 */
final class RateLimitMiddleware implements Middleware
{
    private RateLimiter $limiter;

    /**
     * @param string $key Unique identifier for this limit
     * @param int $maxAttempts Maximum allowed attempts within the window
     * @param int $windowSeconds Time window in seconds
     */
    public function __construct(string $key, int $maxAttempts, int $windowSeconds)
    {
        $this->limiter = new RateLimiter($key, $maxAttempts, $windowSeconds);
    }

    /**
     * Check rate limit before processing request.
     */
    public function handle(Request $request): void
    {
        $ip = $this->getClientIp($request);

        if (!$this->limiter->attempt($ip)) {
            $retryAfter = $this->limiter->getRetryAfter($ip);

            // Set Retry-After header before sending response
            header('Retry-After: ' . $retryAfter);

            // Client IPs are never logged (PII) — limiter key is enough to
            // identify which endpoint budget was exhausted.
            ErrorLogger::logEvent('warning', 'Rate limit exceeded', $request, [
                'retry_after' => $retryAfter,
            ]);

            $requestId = ErrorLogger::currentRequestId($request);
            Response::json([
                'error' => 'Too many requests. Please try again later.',
                'retry_after' => $retryAfter,
            ], 429, $requestId);
        }
    }

    /**
     * Get the client's IP address, trusting X-Forwarded-For only from
     * configured trusted proxies. Otherwise REMOTE_ADDR is used so a
     * client cannot spoof the rate-limit identifier.
     *
     * Configure via TRUSTED_PROXIES (comma-separated IPs, e.g.
     * "10.0.0.1, 127.0.0.1"). Empty = never trust the header (direct
     * connections / local dev default, fail-closed).
     */
    private function getClientIp(Request $request): string
    {
        return ClientIpResolver::resolve($request);
    }
}
