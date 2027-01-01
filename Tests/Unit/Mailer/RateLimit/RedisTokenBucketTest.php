<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\RateLimit;

use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RateLimitUnavailableException;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RedisTokenBucket;
use MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Transport\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use Predis\Response\Error;
use Psr\Log\LoggerInterface;

class RedisTokenBucketTest extends TestCase
{
    public function testAsksRedisForTheTokensAndReturnsOnceItHasThem(): void
    {
        $bucket = $this->createBucket([0]);

        $bucket->acquire(20, 200, false);

        $this->assertSame([['eval', 1, 'mautic_ses_token_bucket', 200, 20]], $bucket->calls);
        $this->assertSame([], $bucket->pauses);
    }

    public function testWaitsAsLongAsRedisSays(): void
    {
        $bucket = $this->createBucket([75000, 1200, 0]);

        $bucket->acquire(20, 200, false);

        $this->assertSame([75000, 1200], $bucket->pauses);
        $this->assertSame(1, $bucket->createdClients);
    }

    public function testCommandWaitsThirtySecondsThenLeavesTheEmailToTheQueue(): void
    {
        $logger = new RecordingLogger();
        $bucket = $this->createBucket([new \RuntimeException('Connection refused')], true, $logger);

        try {
            $bucket->acquire(20, 200, false);
            $this->fail('Expected RateLimitUnavailableException.');
        } catch (RateLimitUnavailableException $exception) {
            $this->assertSame('Unable to read the SES send limit from Redis, so nothing was sent: Connection refused', $exception->getMessage());
            $this->assertSame(60000, $exception->getRetryDelay());
        }

        $this->assertSame(array_fill(0, 30, 1000000), $bucket->pauses);
        $this->assertSame([['level' => 'error', 'message' => 'Unable to read the SES send limit from Redis, sending waits: Connection refused']], $logger->records);
    }

    public function testSendsWithANewConnectionOnceRedisIsBack(): void
    {
        $bucket = $this->createBucket([new \RuntimeException('Connection refused'), new \RuntimeException('Connection refused'), 0]);

        $bucket->acquire(20, 200, false);

        $this->assertSame(3, $bucket->createdClients);
        $this->assertSame([1000000, 1000000], $bucket->pauses);
    }

    public function testWebRequestDoesNotWaitForRedis(): void
    {
        $bucket = $this->createBucket([new \RuntimeException('Connection refused')], false);

        $this->expectException(RateLimitUnavailableException::class);

        try {
            $bucket->acquire(1, 200, false);
        } finally {
            $this->assertSame([], $bucket->pauses);
        }
    }

    public function testPartlySentEmailWaitsUntilRedisIsBack(): void
    {
        $bucket = $this->createBucket([...array_fill(0, 100, new \RuntimeException('Connection refused')), 0]);

        $bucket->acquire(20, 200, true);

        $this->assertCount(100, $bucket->pauses);
    }

    /**
     * @dataProvider provideRepliesWithoutTokens
     */
    #[DataProvider('provideRepliesWithoutTokens')]
    public function testReplyWithoutAnAnswerIsNotTakenAsTokens(mixed $reply, string $expectedReason): void
    {
        $bucket = $this->createBucket([$reply], false);

        $this->expectException(RateLimitUnavailableException::class);
        $this->expectExceptionMessage($expectedReason);

        $bucket->acquire(20, 200, false);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function provideRepliesWithoutTokens(): array
    {
        return [
            'error from Redis' => [new Error('OOM command not allowed when used memory > maxmemory.'), 'OOM command not allowed'],
            'empty reply'      => [null, 'unexpected reply'],
        ];
    }

    /**
     * @dataProvider provideWrongAddresses
     */
    #[DataProvider('provideWrongAddresses')]
    public function testWrongAddressStaysOutOfTheError(string $dsn): void
    {
        $bucket = new class($dsn) extends RedisTokenBucket {
            protected function isCommandLine(): bool
            {
                return false;
            }
        };

        try {
            $bucket->acquire(20, 200, false);
            $this->fail('Expected RateLimitUnavailableException.');
        } catch (RateLimitUnavailableException $exception) {
            for ($error = $exception; null !== $error; $error = $error->getPrevious()) {
                $this->assertStringNotContainsString('hidden-password', $error->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideWrongAddresses(): array
    {
        return [
            'other scheme'      => ['http://:hidden-password@redis:6379'],
            'no host'           => ['redis://:hidden-password@'],
            'nobody listening'  => ['redis://:hidden-password@127.0.0.1:1'],
        ];
    }

    /**
     * Creates a bucket whose Redis gives the replies in order and then repeats the last one, on a clock that only the pauses move.
     *
     * @param array<int, mixed> $replies an exception is thrown, anything else is returned
     */
    private function createBucket(array $replies, bool $isCommandLine = true, ?LoggerInterface $logger = null): object
    {
        $client = $this->createMock(ClientInterface::class);

        $bucket = new class($client, $isCommandLine, $logger) extends RedisTokenBucket {
            /** @var array<int, array<int, mixed>> each call without its script */
            public array $calls = [];

            /** @var array<int, int> */
            public array $pauses = [];

            public int $createdClients = 0;

            public function __construct(private ClientInterface $redis, private bool $isCommandLine, ?LoggerInterface $logger)
            {
                parent::__construct('redis://redis', $logger);
            }

            protected function createClient(): ClientInterface
            {
                ++$this->createdClients;

                return $this->redis;
            }

            protected function pause(int $microseconds): void
            {
                $this->pauses[] = $microseconds;
            }

            protected function getTime(): float
            {
                return array_sum($this->pauses) / 1e6;
            }

            protected function isCommandLine(): bool
            {
                return $this->isCommandLine;
            }
        };

        $client->method('__call')->willReturnCallback(static function (string $command, array $arguments) use ($bucket, &$replies): mixed {
            $bucket->calls[] = [$command, ...array_slice($arguments, 1)];
            $reply           = count($replies) > 1 ? array_shift($replies) : $replies[0];

            if ($reply instanceof \Throwable) {
                throw $reply;
            }

            return $reply;
        });

        return $bucket;
    }
}
