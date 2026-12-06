<?php

namespace Siberfx\Typesense\Support;

use Typesense\Exceptions\ObjectAlreadyExists;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\ObjectUnprocessable;
use Typesense\Exceptions\RequestMalformed;
use Typesense\Exceptions\RequestUnauthorized;
use Typesense\Exceptions\ServiceUnavailable;
use Typesense\Exceptions\TypesenseClientError;

/**
 * A multi-search answers HTTP 200 even when some of its searches failed; each
 * failed search carries `code` and `error` in its entry of `results`. This
 * turns those entries into the matching Typesense exceptions.
 */
final class MultiSearchErrors
{
    /**
     * The exception for one failed search entry.
     */
    public static function exceptionFor(array $result, ?int $index = null): TypesenseClientError
    {
        $exception = match ((int) ($result['code'] ?? 500)) {
            400 => new RequestMalformed,
            401 => new RequestUnauthorized,
            404 => new ObjectNotFound,
            409 => new ObjectAlreadyExists,
            422 => new ObjectUnprocessable,
            503 => new ServiceUnavailable,
            default => new TypesenseClientError,
        };

        $message = (string) ($result['error'] ?? 'Unknown multi-search error.');

        return $exception->setMessage($index === null ? $message : "Search #{$index} failed: {$message}");
    }

    /**
     * Throw for the first failed search of a multi-search response.
     *
     * @throws TypesenseClientError
     */
    public static function assertNone(array $response): array
    {
        foreach ($response['results'] ?? [] as $index => $result) {
            if (is_array($result) && isset($result['error'])) {
                throw self::exceptionFor($result, (int) $index);
            }
        }

        return $response;
    }
}
