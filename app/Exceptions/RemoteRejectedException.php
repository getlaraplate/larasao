<?php

declare(strict_types=1);

namespace Laraplate\SAO\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * The remote tracker or VCS answered with something other than a success that is
 * not worth retrying as is: a bad credential (401), a missing repository (404), a
 * refused request (403 without a rate limit). Like {@see RemoteUnavailableException}
 * it stops a page walk where it is, so an error body is never read as an empty page
 * and the cursor or watermark behind it never advances.
 */
final class RemoteRejectedException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    /**
     * Returns on a 2xx. Throws {@see RemoteUnavailableException} for a 429, a 5xx or a
     * GitHub rate-limited 403, and this exception for any other non-2xx answer.
     */
    public static function throwUnlessSuccessful(Response $response): void
    {
        RemoteUnavailableException::throwIfUnavailable($response);

        if ($response->successful()) {
            return;
        }

        $message = $response->json('message');
        $detail = is_string($message) && $message !== '' ? ": {$message}" : '.';

        throw new self("The remote answered HTTP {$response->status()}{$detail}", $response->status());
    }
}
