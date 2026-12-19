<?php

declare(strict_types=1);

namespace Laraplate\SAO\Exceptions;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * The remote tracker or VCS refused to answer right now: rate limited (429, or a
 * 403 that reports no rate limit left), failing on its side (5xx), or unreachable. A page walk that meets it must stop where it is and
 * be retried later, never read the error body as an empty page and carry on, so
 * the cursor or watermark behind it does not advance.
 */
final class RemoteUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    /**
     * Runs an HTTP request and turns a connection failure (refused, DNS, timeout)
     * into this exception, so a transport error is retried like a 5xx.
     *
     * @param  Closure(): Response  $request
     */
    public static function around(Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new self('The remote could not be reached: ' . $exception->getMessage(), 0);
        }
    }

    /**
     * Throws when the response is a 429, a 5xx, or a 403 that says the rate limit
     * is spent (`x-ratelimit-remaining: 0`, or a `Retry-After`); returns otherwise.
     */
    public static function throwIfUnavailable(Response $response): void
    {
        if (! self::isUnavailable($response)) {
            return;
        }

        throw new self(
            "The remote answered HTTP {$response->status()}.",
            $response->status(),
            self::retryAfterSeconds($response),
        );
    }

    /**
     * Whether the answer is a 429, a 5xx, or a 403 that says the rate limit is spent.
     */
    public static function isUnavailable(Response $response): bool
    {
        $status = $response->status();

        return $status === 429
            || $status >= 500
            || ($status === 403 && ($response->header('x-ratelimit-remaining') === '0' || $response->header('Retry-After') !== ''));
    }

    public static function retryAfterSeconds(Response $response): ?int
    {
        $retryAfter = $response->header('Retry-After');

        if (is_numeric($retryAfter)) {
            return max(1, (int) $retryAfter);
        }

        $reset = $response->header('x-ratelimit-reset');

        return is_numeric($reset) ? max(1, (int) $reset - time()) : null;
    }
}
