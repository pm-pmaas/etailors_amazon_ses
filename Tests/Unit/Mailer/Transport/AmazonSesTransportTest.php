<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Transport;

use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\EmailBundle\Entity\Email as MauticEmail;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\AmazonSesBundle\Mailer\Factory\AmazonSesTransportFactory;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RateLimitUnavailableException;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RedisTokenBucket;
use MauticPlugin\AmazonSesBundle\Mailer\Transport\AmazonSesTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class AmazonSesTransportTest extends TestCase
{
    public function testCurrentMessageAndEnvelopeAreAvailableToSubclasses(): void
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);

        $this->assertTrue($reflection->getMethod('getMessage')->isProtected());
        $this->assertTrue($reflection->getMethod('getEnvelope')->isProtected());
    }

    public function testAddsMauticEmailIdToSesTags(): void
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->text('Test');
        $message->getHeaders()->addTextHeader('X-EMAIL-ID', '42');

        $messageProperty = $reflection->getProperty('message');
        $messageProperty->setValue($transport, $message);

        $payload = [];
        $method = $reflection->getMethod('addSesHeaders');
        $method->invokeArgs($transport, [&$payload, &$message, []]);

        $this->assertContains(
            ['Name' => 'X-EMAIL-ID', 'Value' => '42'],
            $payload['EmailTags']
        );
    }

    public function testAcquireTokensThrowsTransportExceptionWhenBucketFileCannotBeOpened(): void
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        $loggerProperty = $reflection->getProperty('logger');
        $loggerProperty->setAccessible(true);
        $loggerProperty->setValue($transport, new NullLogger());

        $method = new \ReflectionMethod(AmazonSesTransport::class, 'acquireTokens');
        $method->setAccessible(true);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to open SES rate limit token bucket file');

        $method->invoke($transport, __DIR__, 1, 1);
    }

    public function testTotalBatchFailureIsRetriedByMessenger(): void
    {
        $transport = $this->createTransportWithLogger(new NullLogger());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send an email: All 2 sends failed for this batch.');

        $this->invokeProcessFailures($transport, ['first@example.com', 'second@example.com'], 2, new \RuntimeException('second'));
    }

    public function testTotalBatchFailureKeepsLastSesErrorAsPrevious(): void
    {
        $transport  = $this->createTransportWithLogger(new NullLogger());
        $lastReason = $this->sesError(400, 'MessageRejected', 'Email address is not verified.');

        try {
            $this->invokeProcessFailures($transport, ['first@example.com', 'second@example.com'], 2, $lastReason);
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertSame($lastReason, $exception->getPrevious());
            $this->assertStringContainsString(
                'Last error: SES answered with HTTP 400 MessageRejected: Email address is not verified.',
                $exception->getMessage()
            );
        }
    }

    public function testTotalBatchFailureReportsNoAnswerFromSes(): void
    {
        $transport = $this->createTransportWithLogger(new NullLogger());
        $reason    = $this->noAnswerError();

        try {
            $this->invokeProcessFailures($transport, ['first@example.com'], 1, $reason);
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertSame($reason, $exception->getPrevious());
            $this->assertStringContainsString(
                'Last error: no answer from SES (connection error or timeout): Error executing "SendEmail": cURL error 28: Operation timed out',
                $exception->getMessage()
            );
        }
    }

    public function testSendFailureKeepsSesErrorAsDirectCause(): void
    {
        $lastError = $this->sesError(400, 'MessageRejected', 'Email address is not verified.');
        $handler   = new MockHandler([$lastError]);

        try {
            $this->createSendingTransport($handler)->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertCount(0, $handler, 'Expected 1 send without inline retry.');
            $this->assertSame($lastError, $exception->getPrevious());
            $this->assertSame(
                'Unable to send an email: All 1 sends failed for this batch. '
                .'Last error: SES answered with HTTP 400 MessageRejected: Email address is not verified.',
                $exception->getMessage()
            );
        }
    }

    public function testSendWithoutAnswerKeepsConnectionErrorAsDirectCause(): void
    {
        $lastError = $this->noAnswerError();
        $handler   = new MockHandler([$this->noAnswerError(), $this->noAnswerError(), $this->noAnswerError(), $lastError]);

        try {
            $this->createSendingTransport($handler)->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertCount(0, $handler, 'Expected 1 send and 3 inline retries.');
            $this->assertSame($lastError, $exception->getPrevious());
            $this->assertStringContainsString(
                'Last error: no answer from SES (connection error or timeout)',
                $exception->getMessage()
            );
        }
    }

    /**
     * @dataProvider provideTransientErrors
     */
    #[DataProvider('provideTransientErrors')]
    public function testTransientErrorIsRetriedInline(AwsException $error): void
    {
        $handler = new MockHandler([$error, new Result(['MessageId' => 'id'])]);

        $this->assertNotNull($this->createSendingTransport($handler)->send($this->sendableMessage()));
        $this->assertCount(0, $handler, 'Expected 1 send and 1 inline retry.');
    }

    /**
     * @return array<string, array{AwsException}>
     */
    public static function provideTransientErrors(): array
    {
        return [
            'no answer'              => [self::noAnswerError()],
            'no response, cURL 56'   => [new AwsException('Error executing "SendEmail": cURL error 56: Recv failure', new Command('SendEmail'))],
            'HTTP 500'               => [self::sesError(500, 'InternalFailure', 'Internal failure.')],
            'HTTP 503'               => [self::sesError(503, 'ServiceUnavailable', 'Service unavailable.')],
            'TooManyRequests (429)'  => [self::sesError(429, 'TooManyRequestsException', 'Too many requests.')],
            'ThrottlingException'    => [self::sesError(400, 'ThrottlingException', 'Rate exceeded.')],
            'LimitExceededException' => [self::sesError(400, 'LimitExceededException', 'Limit exceeded.')],
        ];
    }

    /**
     * @dataProvider providePermanentErrors
     */
    #[DataProvider('providePermanentErrors')]
    public function testPermanentErrorFailsAfterOneCall(AwsException $error): void
    {
        $handler = new MockHandler([$error, new Result(['MessageId' => 'id'])]);

        try {
            $this->createSendingTransport($handler)->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertSame($error, $exception->getPrevious());
            $this->assertCount(1, $handler, 'Expected 1 send without inline retry.');
        }
    }

    /**
     * @return array<string, array{AwsException}>
     */
    public static function providePermanentErrors(): array
    {
        return [
            'MessageRejected'                    => [self::sesError(400, 'MessageRejected', 'Email address is not verified.')],
            'BadRequestException'                => [self::sesError(400, 'BadRequestException', 'Bad request.')],
            'MailFromDomainNotVerifiedException' => [self::sesError(400, 'MailFromDomainNotVerifiedException', 'Not verified.')],
            'AccountSuspendedException'          => [self::sesError(400, 'AccountSuspendedException', 'Account suspended.')],
            'SendingPausedException'             => [self::sesError(400, 'SendingPausedException', 'Sending paused.')],
            'NotFoundException'                  => [self::sesError(404, 'NotFoundException', 'Not found.')],
            'AccessDeniedException (403)'        => [self::sesError(403, 'AccessDeniedException', 'Access denied.')],
        ];
    }

    /**
     * @dataProvider provideInlineRetries
     */
    #[DataProvider('provideInlineRetries')]
    public function testTransientErrorIsRetriedUpToTheConfiguredCount(int $inlineRetries): void
    {
        $handler = new MockHandler(array_map(static fn () => self::noAnswerError(), range(1, 8)));
        $client  = new SesV2Client([
            'version'     => 'latest',
            'region'      => 'eu-west-1',
            'credentials' => ['key' => 'access-key', 'secret' => 'secret-key'],
            'handler'     => $handler,
            'retries'     => 0,
        ]);

        try {
            $this->createTransportForClient($client, ['inlineRetries' => $inlineRetries])->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException) {
            $this->assertCount(8 - ($inlineRetries + 1), $handler);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function provideInlineRetries(): array
    {
        return [
            'no inline retry' => [0],
            'one'             => [1],
            'five'            => [5],
        ];
    }

    /**
     * Worst case number of SES calls = sdk_max_attempts x (inline_retries + 1).
     *
     * @param array<string, string> $options DSN options
     *
     * @dataProvider provideWorstCase
     */
    #[DataProvider('provideWorstCase')]
    public function testWorstCaseNumberOfCalls(array $options, int $expectedCalls): void
    {
        $handler = new MockHandler(array_map(
            static fn () => static fn ($command) => new AwsException('No answer', $command, ['connection_error' => true]),
            range(1, 13)
        ));
        $dsn        = new Dsn('mautic+ses+api', 'default', 'access-key', 'secret-key', null, $options + ['region' => 'eu-west-1']);
        $reflection = new \ReflectionClass(AmazonSesTransportFactory::class);
        $factory    = $reflection->newInstanceWithoutConstructor();
        $client     = $factory->initAmazonClient($dsn, $handler);
        $retries    = (new \ReflectionMethod(AmazonSesTransportFactory::class, 'getInlineRetries'))->invoke($factory, $dsn);

        try {
            $this->createTransportForClient($client, ['inlineRetries' => $retries])->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException) {
            $this->assertSame($expectedCalls, 13 - count($handler));
        }
    }

    /**
     * @return array<string, array{array<string, string>, int}>
     */
    public static function provideWorstCase(): array
    {
        return [
            'defaults'                     => [[], 12],
            'sdk 1 attempt, 3 retries'     => [['sdk_max_attempts' => '1'], 4],
            'sdk 2 attempts, 1 retry'      => [['sdk_max_attempts' => '2', 'inline_retries' => '1'], 4],
            'sdk 1 attempt, no retry'      => [['sdk_max_attempts' => '1', 'inline_retries' => '0'], 1],
        ];
    }

    public function testRetryStopsWhenTransientErrorTurnsPermanent(): void
    {
        $permanent = self::sesError(400, 'MessageRejected', 'Email address is not verified.');
        $handler   = new MockHandler([
            self::sesError(503, 'ServiceUnavailable', 'Service unavailable.'),
            $permanent,
            new Result(['MessageId' => 'id']),
        ]);

        try {
            $this->createSendingTransport($handler)->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertSame($permanent, $exception->getPrevious());
            $this->assertCount(1, $handler, 'Expected 1 send and 1 inline retry.');
        }
    }

    public function testErrorTheSdkTreatsAsRetryableIsRetriedInline(): void
    {
        // "RequestLimitExceeded" is not in the plugin fallback list; only the SDK retry middleware marks it retryable.
        $error   = self::sesError(400, 'RequestLimitExceeded', 'Request limit exceeded.');
        $handler = new MockHandler([$error, new Result(['MessageId' => 'id'])]);

        $transport = $this->createSendingTransport($handler, null, ['mode' => 'legacy', 'max_attempts' => 1]);

        $this->assertNotNull($transport->send($this->sendableMessage()));
        $this->assertTrue($error->isMaxRetriesExceeded());
        $this->assertCount(0, $handler, 'Expected 1 send and 1 inline retry.');
    }

    public function testPartialFailureRetriesOnlyTheFailedRecipient(): void
    {
        $sentTo  = [];
        $send    = function (string $failFor) use (&$sentTo): callable {
            return function (CommandInterface $command) use (&$sentTo, $failFor) {
                $recipient = $command['Destination']['ToAddresses'][0];
                $sentTo[]  = $recipient;

                return $recipient === $failFor
                    ? new AwsException('Error executing "SendEmail"', $command, ['connection_error' => true])
                    : new Result(['MessageId' => 'id']);
            };
        };
        $handler = new MockHandler([$send('b@example.com'), $send('b@example.com'), $send('none')]);
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to('a@example.com')
            ->subject('Test')
            ->text('Test')
            ->html('<p>Test</p>');
        $message->addMetadata('a@example.com', ['name' => '', 'hashId' => 'hash-a', 'tokens' => []]);
        $message->addMetadata('b@example.com', ['name' => '', 'hashId' => 'hash-b', 'tokens' => []]);

        $sentMessage = $this->createSendingTransport($handler)->send($message);

        $this->assertNotNull($sentMessage);
        $this->assertSame(['a@example.com', 'b@example.com', 'b@example.com'], $sentTo);
        $this->assertCount(0, $handler);
    }

    public function testMixedBatchRetriesOnlyTheTransientFailure(): void
    {
        $sentTo  = [];
        $send    = function (int $call) use (&$sentTo): callable {
            return function (CommandInterface $command) use (&$sentTo, $call) {
                $recipient = $command['Destination']['ToAddresses'][0];
                $sentTo[]  = $recipient;

                if ('a@example.com' === $recipient) {
                    return self::sesError(400, 'MessageRejected', 'Email address is not verified.');
                }

                return 1 === $call
                    ? new AwsException('Error executing "SendEmail"', $command, ['connection_error' => true])
                    : new Result(['MessageId' => 'id']);
            };
        };
        $handler = new MockHandler([$send(1), $send(1), $send(2)]);
        $logger  = new RecordingLogger();
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to('a@example.com')
            ->subject('Test')
            ->text('Test')
            ->html('<p>Test</p>');
        $message->addMetadata('a@example.com', ['name' => '', 'hashId' => 'hash-a', 'tokens' => []]);
        $message->addMetadata('b@example.com', ['name' => '', 'hashId' => 'hash-b', 'tokens' => []]);

        $sentMessage = $this->createSendingTransport($handler, null, 0, $logger)->send($message);

        $this->assertNotNull($sentMessage);
        $this->assertSame(['a@example.com', 'b@example.com', 'b@example.com'], $sentTo);
        $this->assertCount(0, $handler);
        $this->assertContains(
            ['level' => 'error', 'message' => '1 of 2 recipients failed: a@example.com'],
            $logger->records
        );
    }

    public function testTokenBucketErrorKeepsPrefixAndCause(): void
    {
        $transport = $this->createSendingTransport(new MockHandler(), '/nonexistent-ses-cache-dir');

        try {
            $transport->send($this->sendableMessage());
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertStringStartsWith(
                'Unable to send an email: Unable to open SES rate limit token bucket file',
                $exception->getMessage()
            );
            $this->assertInstanceOf(TransportException::class, $exception->getPrevious());
        }
    }

    public function testRedisTokenBucketReplacesTheFile(): void
    {
        $acquired = [];
        $bucket   = $this->createMock(RedisTokenBucket::class);
        $bucket->method('acquire')->willReturnCallback(static function (int $tokens, int $rate, bool $isPartlySent) use (&$acquired): void {
            $acquired[] = [$tokens, $rate, $isPartlySent];
        });
        $handler = new MockHandler([new Result(['MessageId' => 'a']), new Result(['MessageId' => 'b'])]);
        $message = $this->sendableMessage()->html('<p>Test</p>');
        $message->addMetadata('a@example.com', ['name' => '', 'hashId' => 'hash-a', 'tokens' => []]);
        $message->addMetadata('b@example.com', ['name' => '', 'hashId' => 'hash-b', 'tokens' => []]);

        $this->createTransportForClient($this->createClient($handler), ['maxSendRate' => 10], '/nonexistent-ses-cache-dir', null, $bucket)->send($message);

        $this->assertSame([[1, 10, false], [1, 10, true]], $acquired);
        $this->assertCount(0, $handler);
    }

    public function testRedisOutageAfterARejectedBatchAllowsRequeue(): void
    {
        $bucket = $this->createMock(RedisTokenBucket::class);
        $bucket->expects($this->exactly(2))->method('acquire')->with(1, 10, false)
            ->willReturnOnConsecutiveCalls(null, $this->throwException(new RateLimitUnavailableException('Redis unavailable')));
        $handler = new MockHandler([self::sesError(400, 'MessageRejected', 'Rejected'), new Result(['MessageId' => 'b'])]);
        $message = $this->sendableMessage()->html('<p>Test</p>');
        $message->addMetadata('a@example.com', ['name' => '', 'hashId' => 'hash-a', 'tokens' => []]);
        $message->addMetadata('b@example.com', ['name' => '', 'hashId' => 'hash-b', 'tokens' => []]);

        $this->expectException(RateLimitUnavailableException::class);
        try {
            $this->createTransportForClient($this->createClient($handler), ['maxSendRate' => 10], null, null, $bucket)->send($message);
        } finally {
            $this->assertCount(1, $handler);
        }
    }

    public function testRedisLimitAppliesToInlineRetriesAndTracksSuccessfulRetry(): void
    {
        $acquired = [];
        $bucket = $this->createMock(RedisTokenBucket::class);
        $bucket->method('acquire')->willReturnCallback(static function (int $tokens, int $rate, bool $isPartlySent) use (&$acquired): void {
            $acquired[] = [$tokens, $rate, $isPartlySent];
        });
        $handler = new MockHandler([
            self::sesError(429, 'ThrottlingException', 'Too many requests'),
            new Result(['MessageId' => 'a']),
            new Result(['MessageId' => 'b']),
        ]);
        $message = $this->sendableMessage()->html('<p>Test</p>');
        $message->addMetadata('a@example.com', ['name' => '', 'hashId' => 'hash-a', 'tokens' => []]);
        $message->addMetadata('b@example.com', ['name' => '', 'hashId' => 'hash-b', 'tokens' => []]);

        $this->createTransportForClient($this->createClient($handler), ['maxSendRate' => 10], null, null, $bucket)->send($message);

        $this->assertSame([[1, 10, false], [1, 10, false], [1, 10, true]], $acquired);
        $this->assertCount(0, $handler);
    }

    public function testUnavailableSendLimitReachesMessengerAndNothingIsSent(): void
    {
        $unavailable = new RateLimitUnavailableException('Unable to read the SES send limit from Redis');
        $bucket      = $this->createMock(RedisTokenBucket::class);
        $bucket->method('acquire')->willThrowException($unavailable);
        $handler   = new MockHandler([new Result(['MessageId' => 'id'])]);
        $transport = $this->createTransportForClient($this->createClient($handler), [], null, null, $bucket);

        try {
            $transport->send($this->sendableMessage());
            $this->fail('Expected RateLimitUnavailableException.');
        } catch (RateLimitUnavailableException $exception) {
            $this->assertSame($unavailable, $exception);
            $this->assertInstanceOf(RecoverableExceptionInterface::class, $exception);
        }

        $this->assertCount(1, $handler);
    }

    public function testUnexpectedSendErrorIsKeptAsPrevious(): void
    {
        $transport = $this->createTransportWithLogger(new NullLogger());
        $message   = (new Email())->from('sender@example.com')->to('recipient@example.com')->text('Test');
        $method    = new \ReflectionMethod(AmazonSesTransport::class, 'doSend');

        try {
            $method->invoke($transport, new SentMessage($message, Envelope::create($message)));
            $this->fail('Expected TransportException.');
        } catch (TransportException $exception) {
            $this->assertInstanceOf(\Exception::class, $exception->getPrevious());
            $this->assertSame(
                'Unable to send an email: Message must be an instance of '.MauticMessage::class.' .',
                $exception->getMessage()
            );
        }
    }

    public function testPartialBatchFailureIsLoggedWithoutRetryingAcceptedRecipients(): void
    {
        $logger    = new RecordingLogger();
        $transport = $this->createTransportWithLogger($logger);

        $this->invokeProcessFailures($transport, ['failed@example.com'], 2, new \RuntimeException('failed'));

        $this->assertSame([
            ['level' => 'error', 'message' => '1 of 2 recipients failed: failed@example.com'],
        ], $logger->records);
    }

    public function testPartialFailureKeepsRejectedMetadataWhenMauticHasNoDateHandover(): void
    {
        $message = $this->messageWithAcceptedAndRejectedRecipient();
        $transport = $this->createTransportStampingDateHandover(false);
        (new \ReflectionProperty(AmazonSesTransport::class, 'message'))->setValue($transport, $message);

        $this->invokeProcessFailures($transport, ['"Ana" <failed@example.com>'], 2, new \RuntimeException('failed'));

        $this->assertSame(['accepted@example.com', 'failed@example.com'], array_keys($message->getMetadata()));
        $this->assertSame('hash-failed', $message->getLeadIdHash());
    }

    public function testPartialFailureDropsRejectedMetadataWhenMauticStampsDateHandover(): void
    {
        $message = $this->messageWithAcceptedAndRejectedRecipient();
        $transport = $this->createTransportStampingDateHandover(true);
        (new \ReflectionProperty(AmazonSesTransport::class, 'message'))->setValue($transport, $message);

        $this->invokeProcessFailures($transport, ['"Ana" <failed@example.com>'], 2, new \RuntimeException('failed'));

        $this->assertSame(['accepted@example.com'], array_keys($message->getMetadata()));
        $this->assertSame('hash-accepted', $message->getMetadata()['accepted@example.com']['hashId']);
        $this->assertNull($message->getLeadIdHash());
    }

    public function testPartialFailureMatchesRejectedRecipientOnInternationalDomain(): void
    {
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to('accepted@example.com');
        $message->addMetadata('accepted@example.com', ['name' => '', 'hashId' => 'hash-accepted', 'tokens' => []]);
        $message->addMetadata('failed@bücher.example', ['name' => '', 'hashId' => 'hash-failed', 'tokens' => []]);
        $transport = $this->createTransportStampingDateHandover(true);
        (new \ReflectionProperty(AmazonSesTransport::class, 'message'))->setValue($transport, $message);

        // SES failures carry the encoded (punycode) form of the address.
        $failure = (new Address('failed@bücher.example'))->toString();
        $this->invokeProcessFailures($transport, [$failure], 2, new \RuntimeException('failed'));

        $this->assertSame(['accepted@example.com'], array_keys($message->getMetadata()));
    }

    public function testSetFromResolvesContactFieldTokens(): void
    {
        $transport = $this->createTransportWithEnvelope();
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeSetFrom($transport, $message, $emailEntity, [
            'tokens' => [
                '{contactfield=sender}' => 'contact-sender@example.com',
                '{contactfield=sender_name}' => 'Contact Sender',
            ],
        ]);

        $from = $message->getFrom()[0];
        $this->assertSame('contact-sender@example.com', $from->getAddress());
        $this->assertSame('Contact Sender', $from->getName());
        $this->assertSame('contact-sender@example.com', $message->getSender()?->getAddress());
        $this->assertSame('Contact Sender', $message->getSender()?->getName());
    }

    public function testSetFromKeepsFixedFromValues(): void
    {
        $transport = $this->createTransportWithEnvelope();
        $emailEntity = (new MauticEmail())
            ->setFromAddress('fixed@example.com')
            ->setFromName('Fixed Sender');
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeSetFrom($transport, $message, $emailEntity);

        $from = $message->getFrom()[0];
        $this->assertSame('fixed@example.com', $from->getAddress());
        $this->assertSame('Fixed Sender', $from->getName());
        $this->assertNull($message->getSender());
    }

    public function testSetFromFallsBackWhenContactFieldTokenIsMissing(): void
    {
        $transport = $this->createTransportWithEnvelope();
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeSetFrom($transport, $message, $emailEntity, ['tokens' => []]);

        $from = $message->getFrom()[0];
        $this->assertSame('default@example.com', $from->getAddress());
        $this->assertSame('Default Sender', $from->getName());
    }

    public function testSetFromFallsBackToEnvelopeWhenMessageHasNoValidFrom(): void
    {
        $transport = $this->createTransportWithEnvelope();
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $message = new class extends MauticMessage {
            private bool $throwOnGetFrom = true;

            public function getFrom(): array
            {
                if ($this->throwOnGetFrom) {
                    $this->throwOnGetFrom = false;

                    throw new \RuntimeException('Invalid From header');
                }

                return parent::getFrom();
            }
        };

        $this->invokeSetFrom($transport, $message, $emailEntity, ['tokens' => []]);

        $from = $message->getFrom()[0];
        $this->assertSame('fallback@example.com', $from->getAddress());
        $this->assertSame('Fallback Sender', $from->getName());
    }

    public function testUpdateEmailFieldsResolvesContactFieldTokensFromMailData(): void
    {
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $transport = $this->createTransportWithEnvelopeAndEmailEntity($emailEntity);
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeUpdateEmailFields($transport, $message, [
            'emailId' => 123,
            'tokens' => [
                '{contactfield=sender}' => 'contact-sender@example.com',
                '{contactfield=sender_name}' => 'Contact Sender',
            ],
        ]);

        $from = $message->getFrom()[0];
        $this->assertSame('contact-sender@example.com', $from->getAddress());
        $this->assertSame('Contact Sender', $from->getName());
    }

    public function testUpdateEmailFieldsResolvesContactFieldTokensFromContactMetadata(): void
    {
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $transport = $this->createTransportWithEnvelopeAndEmailEntity($emailEntity);
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeUpdateEmailFields($transport, $message, [
            'emailId' => 123,
            'tokens' => [],
            'lead' => [
                'sender' => 'metadata-sender@example.com',
                'sender_name' => 'Metadata Sender',
            ],
        ]);

        $from = $message->getFrom()[0];
        $this->assertSame('metadata-sender@example.com', $from->getAddress());
        $this->assertSame('Metadata Sender', $from->getName());
    }

    public function testUpdateEmailFieldsResolvesContactFieldTokensFromLeadId(): void
    {
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $lead = new Lead();
        $lead->setFields([
            'core' => [
                'sender' => [
                    'type'  => 'email',
                    'value' => 'lead-sender@example.com',
                ],
                'sender_name' => [
                    'type'  => 'text',
                    'value' => 'Lead Sender',
                ],
            ],
        ]);
        $transport = $this->createTransportWithEnvelopeAndEmailEntity($emailEntity, $lead);
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'));

        $this->invokeUpdateEmailFields($transport, $message, [
            'emailId' => 123,
            'leadId'  => 456,
            'tokens'  => [],
        ]);

        $from = $message->getFrom()[0];
        $this->assertSame('lead-sender@example.com', $from->getAddress());
        $this->assertSame('Lead Sender', $from->getName());
    }

    public function testUpdateEmailFieldsResolvesContactFieldTokensFromLeadDatabaseFields(): void
    {
        $emailEntity = (new MauticEmail())
            ->setFromAddress('{contactfield=sender}')
            ->setFromName('{contactfield=sender_name}');
        $transport = $this->createTransportWithEnvelopeAndEmailEntity($emailEntity, new Lead(), [
            'sender'      => 'database-sender@example.com',
            'sender_name' => 'Database Sender',
        ]);
        $message = (new MauticMessage())
            ->from(new Address('default@example.com', 'Default Sender'))
            ->sender(new Address('default@example.com', 'Default Sender'));

        $this->invokeUpdateEmailFields($transport, $message, [
            'emailId' => 123,
            'leadId'  => 456,
            'tokens'  => [],
        ]);

        $from = $message->getFrom()[0];
        $this->assertSame('database-sender@example.com', $from->getAddress());
        $this->assertSame('Database Sender', $from->getName());
        $this->assertSame('database-sender@example.com', $message->getSender()?->getAddress());
        $this->assertSame('Database Sender', $message->getSender()?->getName());
    }

    /**
     * Tests that a display name SES accepts is kept.
     *
     * @return void
     */
    public function testKeepsDisplayNameThatSesAccepts(): void
    {
        $payloads = $this->convertToPayloads($this->tokenizedMessage('reader@example.com', 'Ana María López'));

        $this->assertSame(['"Ana María López" <reader@example.com>'], $payloads[0]['Destination']['ToAddresses']);
        $this->assertStringContainsString('?= <reader@example.com>', $payloads[0]['Content']['Raw']['Data']);
    }

    /**
     * Tests that a name too long once encoded in the To header is dropped.
     *
     * @return void
     */
    public function testDropsDisplayNameWhenEncodedToHeaderIsTooLong(): void
    {
        $name = trim(str_repeat('Анастасия ', 8));

        $payloads = $this->convertToPayloads($this->tokenizedMessage('reader@example.com', $name));

        $this->assertSame(['reader@example.com'], $payloads[0]['Destination']['ToAddresses']);
        $this->assertStringContainsString("To: reader@example.com\r\n", $payloads[0]['Content']['Raw']['Data']);
    }

    /**
     * Tests that a name too long once quoted in the Destination is dropped.
     *
     * @return void
     */
    public function testDropsDisplayNameWhenQuotedDestinationIsTooLong(): void
    {
        $payloads = $this->convertToPayloads($this->tokenizedMessage('r@example.com', str_repeat('a', 304)));

        $this->assertSame(['r@example.com'], $payloads[0]['Destination']['ToAddresses']);
    }

    /**
     * Tests that a name exactly at the length limit is kept.
     *
     * @return void
     */
    public function testKeepsDisplayNameAtTheLengthLimit(): void
    {
        $name = str_repeat('a', 302);

        $payloads = $this->convertToPayloads($this->tokenizedMessage('r@example.com', $name));

        $this->assertSame(['"'.$name.'" <r@example.com>'], $payloads[0]['Destination']['ToAddresses']);
    }

    /**
     * Tests that a name with a backslash is dropped.
     *
     * @return void
     */
    public function testDropsDisplayNameWithBackslash(): void
    {
        $payloads = $this->convertToPayloads($this->tokenizedMessage('reader@example.com', 'Reader Name\\'));

        $this->assertSame(['reader@example.com'], $payloads[0]['Destination']['ToAddresses']);
        $this->assertStringContainsString("To: reader@example.com\r\n", $payloads[0]['Content']['Raw']['Data']);
    }

    /**
     * Tests that a message without metadata drops unsafe names and keeps safe ones.
     *
     * @return void
     */
    public function testDropsUnsafeDisplayNamesFromMessageWithoutMetadata(): void
    {
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to(new Address('reader@example.com', 'Reader Name\\'))
            ->cc(new Address('copy@example.com', 'Copy Reader'))
            ->text('Test');

        $payloads = $this->convertToPayloads($message);

        $this->assertSame(['reader@example.com'], $payloads[0]['Destination']['ToAddresses']);
        $this->assertSame(['"Copy Reader" <copy@example.com>'], $payloads[0]['Destination']['CcAddresses']);
    }

    /**
     * Tests that a message without metadata keeps SES headers in the payload.
     *
     * @return void
     */
    public function testMessageWithoutMetadataKeepsSesHeadersInPayload(): void
    {
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->replyTo('reply@example.com')
            ->to('reader@example.com')
            ->text('Test');
        $message->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', 'event-set');

        $payloads = $this->convertToPayloads($message);

        $this->assertTrue(
            array_key_exists('ConfigurationSetName', $payloads[0]),
            'No-metadata payload should keep the SES configuration set header.'
        );
        $this->assertSame('event-set', $payloads[0]['ConfigurationSetName']);
        $this->assertSame(['reply@example.com'], $payloads[0]['ReplyToAddresses']);
    }

    /**
     * Builds a tokenized message with one recipient.
     *
     * @param string $recipient the recipient address
     * @param string $name      the recipient display name
     *
     * @return MauticMessage the message with the recipient metadata
     */
    private function tokenizedMessage(string $recipient, string $name): MauticMessage
    {
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to($recipient)
            ->text('Test');
        $message->addMetadata($recipient, ['name' => $name, 'hashId' => 'hash', 'tokens' => []]);

        return $message;
    }

    /**
     * Converts a message into the SES payloads the transport sends.
     *
     * @param MauticMessage $message the message to convert
     *
     * @return array<int, array<string, mixed>> the SES payloads
     */
    private function convertToPayloads(MauticMessage $message): array
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport  = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('message')->setValue($transport, $message);
        $reflection->getProperty('logger')->setValue($transport, new NullLogger());

        return iterator_to_array($transport->convertMessageToRawPayload(), false);
    }

    private function createTransportWithEnvelope(): AmazonSesTransport
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        $envelopeProperty = $reflection->getProperty('envelope');
        $envelopeProperty->setAccessible(true);
        $envelopeProperty->setValue($transport, new Envelope(
            new Address('fallback@example.com', 'Fallback Sender'),
            [new Address('recipient@example.com')]
        ));

        return $transport;
    }

    private function createTransportWithLogger(LoggerInterface $logger): AmazonSesTransport
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($transport, $logger);

        return $transport;
    }

    private static function sesError(int $status, string $code, string $message): AwsException
    {
        return new AwsException('Error executing "SendEmail"', new Command('SendEmail'), [
            'response' => new Response($status),
            'code'     => $code,
            'message'  => $message,
        ]);
    }

    /**
     * Creates a transport that sends through the SDK mock handler, without retry delays.
     *
     * @param int|array<string, mixed> $sdkRetries SDK "retries" client option, 0 disables SDK retries
     */
    private function createSendingTransport(
        MockHandler $handler,
        ?string $cacheDir = null,
        int|array $sdkRetries = 0,
        ?LoggerInterface $logger = null,
    ): AmazonSesTransport {
        return $this->createTransportForClient($this->createClient($handler, $sdkRetries), [], $cacheDir, $logger);
    }

    /**
     * Creates an SES client that sends through the SDK mock handler.
     *
     * @param int|array<string, mixed> $sdkRetries SDK "retries" client option, 0 disables SDK retries
     */
    private function createClient(MockHandler $handler, int|array $sdkRetries = 0): SesV2Client
    {
        return new SesV2Client([
            'version'     => 'latest',
            'region'      => 'eu-west-1',
            'credentials' => ['key' => 'access-key', 'secret' => 'secret-key'],
            'handler'     => $handler,
            'retries'     => $sdkRetries,
        ]);
    }

    /**
     * Creates a transport for the given SES client, without retry delays.
     *
     * @param array<string, mixed> $settings transport settings added to a high send rate
     */
    private function createTransportForClient(
        SesV2Client $client,
        array $settings = [],
        ?string $cacheDir = null,
        ?LoggerInterface $logger = null,
        ?RedisTokenBucket $redisTokenBucket = null,
    ): AmazonSesTransport {
        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getSystemPath')->willReturn($cacheDir ?? sys_get_temp_dir());
        $settings += ['maxSendRate' => 1000];

        return new class($client, $this->createMock(EntityManagerInterface::class), $pathsHelper, $this->createMock(EventDispatcherInterface::class), $logger ?? new NullLogger(), $settings, $redisTokenBucket) extends AmazonSesTransport {
            protected function sleepBeforeRetry(int $microseconds): void
            {
            }
        };
    }

    private function sendableMessage(): MauticMessage
    {
        return (new MauticMessage())
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Test')
            ->text('Test');
    }

    private static function noAnswerError(): AwsException
    {
        return new AwsException(
            'Error executing "SendEmail": cURL error 28: Operation timed out',
            new Command('SendEmail'),
            ['connection_error' => true]
        );
    }

    /**
     * Builds a transport whose date_handover check is fixed, so both Mautic versions can be tested here.
     */
    private function createTransportStampingDateHandover(bool $stampsDateHandover): AmazonSesTransport
    {
        $transport = new class extends AmazonSesTransport {
            public bool $stampsDateHandover = false;

            public function __construct()
            {
            }

            protected function mauticStampsDateHandover(): bool
            {
                return $this->stampsDateHandover;
            }
        };
        $transport->stampsDateHandover = $stampsDateHandover;
        (new \ReflectionProperty(AmazonSesTransport::class, 'logger'))->setValue($transport, new NullLogger());

        return $transport;
    }

    private function messageWithAcceptedAndRejectedRecipient(): MauticMessage
    {
        $message = (new MauticMessage())
            ->from('sender@example.com')
            ->to('accepted@example.com');
        $message->addMetadata('accepted@example.com', ['name' => '', 'hashId' => 'hash-accepted', 'tokens' => []]);
        $message->addMetadata('failed@example.com', ['name' => 'Ana', 'hashId' => 'hash-failed', 'tokens' => []]);
        $message->updateLeadIdHash('hash-failed');

        return $message;
    }

    /**
     * @param string[] $failures
     */
    private function invokeProcessFailures(AmazonSesTransport $transport, array $failures, int $attempted, \Throwable $lastReason): void
    {
        $method = new \ReflectionMethod(AmazonSesTransport::class, 'processFailures');
        $method->invoke($transport, $failures, $attempted, $lastReason);
    }

    private function createTransportWithEnvelopeAndEmailEntity(MauticEmail $emailEntity, ?Lead $lead = null, array $leadFieldValues = []): AmazonSesTransport
    {
        $transport = $this->createTransportWithEnvelope();
        $entityManager = new class($emailEntity, $lead, $leadFieldValues) {
            public function __construct(private MauticEmail $emailEntity, private ?Lead $lead, private array $leadFieldValues)
            {
            }

            public function getRepository(string $className): object
            {
                return new class($className, $this->emailEntity, $this->lead) {
                    public function __construct(private string $className, private MauticEmail $emailEntity, private ?Lead $lead)
                    {
                    }

                    public function find(int $id): MauticEmail|Lead|null
                    {
                        if (Lead::class === $this->className) {
                            return $this->lead;
                        }

                        return $this->emailEntity;
                    }
                };
            }

            public function getConnection(): object
            {
                return new class($this->leadFieldValues) {
                    public function __construct(private array $leadFieldValues)
                    {
                    }

                    public function quoteIdentifier(string $identifier): string
                    {
                        return '`'.$identifier.'`';
                    }

                    public function fetchOne(string $query, array $params): mixed
                    {
                        preg_match('/SELECT `([^`]+)` FROM/', $query, $matches);

                        return $this->leadFieldValues[$matches[1] ?? ''] ?? false;
                    }
                };
            }

            public function getClassMetadata(string $className): object
            {
                return new class {
                    public function getTableName(): string
                    {
                        return 'leads';
                    }
                };
            }
        };
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $entityManagerProperty = $reflection->getProperty('entityManager');
        $entityManagerProperty->setAccessible(true);
        $entityManagerProperty->setValue($transport, $entityManager);

        return $transport;
    }

    private function invokeSetFrom(AmazonSesTransport $transport, MauticMessage $message, MauticEmail $emailEntity, array $mailData = []): void
    {
        $method = new \ReflectionMethod(AmazonSesTransport::class, 'setFrom');
        $method->setAccessible(true);
        $method->invoke($transport, $message, $emailEntity, $mailData);
    }

    private function invokeUpdateEmailFields(AmazonSesTransport $transport, MauticMessage $message, array $mailData = []): void
    {
        $method = new \ReflectionMethod(AmazonSesTransport::class, 'updateEmailFields');
        $method->setAccessible(true);
        $method->invoke($transport, $message, $mailData);
    }
}
