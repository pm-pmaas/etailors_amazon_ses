<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Transport;

use Psr\Log\NullLogger;

/**
 * Records each log message with its level.
 */
final class RecordingLogger extends NullLogger
{
    /** @var array<int, array{level: mixed, message: string}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message];
    }
}
