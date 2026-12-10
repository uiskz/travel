<?php
declare(strict_types=1);

namespace Uiskz\Travel\Tests\Logging;

use Psr\Log\AbstractLogger;

/** Keeps the records logged, for the tests. */
final class MemoryLogger extends AbstractLogger
{
    /** @var array<int, array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
    }
}
