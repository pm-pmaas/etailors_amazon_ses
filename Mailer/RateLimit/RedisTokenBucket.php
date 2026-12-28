<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Mailer\RateLimit;

use Predis\Client;
use Predis\ClientInterface;
use Predis\Response\ErrorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

/**
 * Token bucket in Redis, so that workers on several servers share one send limit. It counts like the bucket file: it starts empty,
 * fills at the send rate and holds at most one second of emails.
 */
class RedisTokenBucket
{
    private const KEY = 'mautic_ses_token_bucket';

    private const CONNECTION_TIMEOUT_SECONDS = 1;

    private const LONGEST_HOLD_SECONDS = 30;

    private const RETRY_INTERVAL_MICROSECONDS = 1000000;

    private const TAKE_TOKENS_SCRIPT = <<<'LUA'
local rate, wanted = tonumber(ARGV[1]), tonumber(ARGV[2])
local serverTime = redis.call('TIME')
local now = tonumber(serverTime[1]) + tonumber(serverTime[2]) / 1000000
local bucket = redis.call('HMGET', KEYS[1], 'tokens', 'last_time')
local tokens, lastTime = tonumber(bucket[1]), tonumber(bucket[2])
if not tokens or not lastTime then
    tokens, lastTime = 0, now
end
tokens = math.min(rate, tokens + math.max(0, now - lastTime) * rate)
local waitMicroseconds = 0
if tokens >= wanted then
    tokens = tokens - wanted
else
    waitMicroseconds = math.ceil((wanted - tokens) / rate * 1000000)
end
redis.call('HSET', KEYS[1], 'tokens', string.format('%.6f', tokens))
redis.call('HSET', KEYS[1], 'last_time', string.format('%.6f', now))
redis.call('EXPIRE', KEYS[1], 3600)
return waitMicroseconds
LUA;

    private ?ClientInterface $client = null;

    /**
     * @param string $dsn the Redis address, in the format of Symfony's Redis cache
     */
    public function __construct(
        private string $dsn,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Waits until the bucket has the tokens and takes them. While Redis cannot be reached nothing is sent: a command waits up to
     * 30 seconds and a web request does not wait.
     *
     * @param int  $tokens       the number of emails about to be sent
     * @param int  $rate         the emails per second all workers may send together
     * @param bool $isPartlySent true once a part of the message is sent. The wait then has no end, because a retry would send that
     *                           part twice
     *
     * @throws RateLimitUnavailableException when Redis cannot be reached and nothing of the message is sent
     */
    public function acquire(int $tokens, int $rate, bool $isPartlySent): void
    {
        $failingSince = null;

        while (true) {
            try {
                $waitMicroseconds = $this->takeTokens($tokens, $rate);
            } catch (\Exception $exception) {
                $this->client = null;
                $isFirstFailure = null === $failingSince;
                $failingSince ??= $this->getTime();
                $longestHold = $this->isCommandLine() ? self::LONGEST_HOLD_SECONDS : 0;

                if (!$isPartlySent && $this->getTime() - $failingSince >= $longestHold) {
                    throw new RateLimitUnavailableException(sprintf('Unable to read the SES send limit from Redis, so nothing was sent: %s', $exception->getMessage()), 0, $exception);
                }

                if ($isFirstFailure) {
                    $this->logger?->error(sprintf('Unable to read the SES send limit from Redis, sending waits: %s', $exception->getMessage()));
                }

                $this->pause(self::RETRY_INTERVAL_MICROSECONDS);

                continue;
            }

            if (0 === $waitMicroseconds) {
                return;
            }

            $failingSince = null;
            $this->pause($waitMicroseconds);
        }
    }

    /**
     * Creates the Redis client. Symfony 5.4 puts the whole address in its error for a wrong one, so the password is taken out.
     */
    protected function createClient(): ClientInterface
    {
        try {
            $client = RedisAdapter::createConnection($this->dsn, [
                'class'        => Client::class,
                'timeout'      => self::CONNECTION_TIMEOUT_SECONDS,
                'read_timeout' => self::CONNECTION_TIMEOUT_SECONDS,
            ]);
        } catch (InvalidArgumentException $exception) {
            throw new \InvalidArgumentException(str_replace($this->dsn, '***', $exception->getMessage()));
        }

        \assert($client instanceof ClientInterface);

        return $client;
    }

    /**
     * Waits. Tests override it to skip the delay.
     */
    protected function pause(int $microseconds): void
    {
        usleep($microseconds);
    }

    /**
     * Returns the seconds of a clock that never goes back.
     */
    protected function getTime(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Tells if a command sends the email, and not a web request a person waits for.
     */
    protected function isCommandLine(): bool
    {
        return 'cli' === \PHP_SAPI;
    }

    /**
     * Takes the tokens when the bucket has them.
     *
     * @return int 0 when the tokens are taken, otherwise the microseconds until the bucket has them
     */
    private function takeTokens(int $tokens, int $rate): int
    {
        $this->client ??= $this->createClient();
        $reply = $this->client->eval(self::TAKE_TOKENS_SCRIPT, 1, self::KEY, $rate, $tokens);

        if (!\is_int($reply)) {
            throw new \RuntimeException($reply instanceof ErrorInterface ? $reply->getMessage() : 'unexpected reply');
        }

        return $reply;
    }
}
