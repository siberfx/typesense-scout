<?php

namespace Siberfx\Typesense\Http;

use Closure;
use DateTimeImmutable;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * PSR-18 client that the Typesense PHP client sends every request through.
 *
 * It retries requests rejected with HTTP 429 (rate limited), waiting as long as
 * the server asks through the `Retry-After` header (or a `retry_after` field in
 * the JSON body). If the server asks for longer than `max_wait_seconds`, the
 * 429 is returned at once rather than blocking the worker.
 *
 * With a logger it records each request: method, path, status, duration and
 * retries. Headers (which carry the API key), query strings (search terms)
 * and bodies (documents) are never logged.
 */
final class TypesenseHttpClient implements ClientInterface
{
    /** @var Closure(float): void */
    private Closure $sleep;

    /**
     * @param  array{retry?: bool, max_retries?: int, max_wait_seconds?: float|int}  $rateLimit
     * @param  (Closure(float): void)|null  $sleep  Waits the given seconds (replaceable in tests).
     * @param  array{level?: string, log_requests?: bool, log_errors?: bool}  $logging
     */
    public function __construct(
        private readonly ClientInterface $inner,
        private readonly array $rateLimit = [],
        ?Closure $sleep = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $logging = [],
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $started = microtime(true);

        try {
            [$response, $retries] = $this->send($request);
        } catch (Throwable $exception) {
            $this->log($request, $started, null, 0, $exception);

            throw $exception;
        }

        $this->log($request, $started, $response->getStatusCode(), $retries);

        return $response;
    }

    /**
     * @return array{0: ResponseInterface, 1: int} The response and the number of retries.
     */
    private function send(RequestInterface $request): array
    {
        $retries = 0;

        while (true) {
            $response = $this->inner->sendRequest($request);

            if ($response->getStatusCode() !== 429 || ! $this->shouldRetry($retries)) {
                return [$response, $retries];
            }

            $wait = $this->retryAfter($response);

            if ($wait > $this->maxWaitSeconds()) {
                return [$response, $retries];
            }

            ($this->sleep)($wait);
            $retries++;

            $body = $request->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
        }
    }

    private function log(RequestInterface $request, float $started, ?int $status, int $retries, ?Throwable $exception = null): void
    {
        if ($this->logger === null) {
            return;
        }

        $failed = $exception !== null || $status === null || $status >= 400;

        if ($failed ? ! self::flag($this->logging['log_errors'] ?? true) : ! self::flag($this->logging['log_requests'] ?? true)) {
            return;
        }

        $context = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'status' => $status,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'retries' => $retries,
        ];

        if ($exception !== null) {
            $context['exception'] = $exception::class.': '.$exception->getMessage();
        }

        $level = $failed ? ($status !== null && $status < 500 ? 'warning' : 'error') : (string) ($this->logging['level'] ?? 'debug');

        $this->logger->log($level, $failed ? 'Typesense request failed' : 'Typesense request', $context);
    }

    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
    }

    private function shouldRetry(int $retries): bool
    {
        // Only an explicit false-like value ("false", "0", false) turns retries off.
        return self::flag($this->rateLimit['retry'] ?? true) && $retries < (int) ($this->rateLimit['max_retries'] ?? 2);
    }

    private function maxWaitSeconds(): float
    {
        return (float) ($this->rateLimit['max_wait_seconds'] ?? 5);
    }

    /**
     * Seconds to wait before retrying: the `Retry-After` header (seconds or an
     * HTTP date), else a `retry_after` field in the JSON body, else one second.
     */
    private function retryAfter(ResponseInterface $response): float
    {
        $header = trim($response->getHeaderLine('Retry-After'));

        if ($header !== '') {
            if (is_numeric($header)) {
                return max(0.0, (float) $header);
            }

            $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $header);
            if ($date !== false) {
                return (float) max(0, $date->getTimestamp() - time());
            }
        }

        $body = $response->getBody();
        $contents = (string) $body;
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $decoded = json_decode($contents, true);
        if (is_array($decoded) && isset($decoded['retry_after']) && is_numeric($decoded['retry_after'])) {
            return max(0.0, (float) $decoded['retry_after']);
        }

        return 1.0;
    }
}
