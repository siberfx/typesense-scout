<?php

namespace Siberfx\Typesense\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that keeps every entry in memory.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array}> */
    public array $entries = [];

    // Untyped $message keeps this compatible with psr/log 1, 2 and 3.
    public function log($level, $message, array $context = []): void
    {
        $this->entries[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
