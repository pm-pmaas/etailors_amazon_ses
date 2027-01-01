<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Mailer\RateLimit;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;

/**
 * Thrown before anything is sent when the shared send limit cannot be read. Symfony Messenger keeps retrying the message, however
 * often it fails.
 */
final class RateLimitUnavailableException extends TransportException implements RecoverableExceptionInterface
{
    private const RETRY_DELAY_MILLISECONDS = 60000;

    /**
     * Returns the wait before the next try. Symfony reads it from version 7.2, older versions use the queue's own delays.
     */
    public function getRetryDelay(): ?int
    {
        return self::RETRY_DELAY_MILLISECONDS;
    }
}
