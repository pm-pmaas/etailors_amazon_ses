<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Transport;

use Mautic\EmailBundle\Entity\Email as MauticEmail;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\AmazonSesBundle\Mailer\Transport\AmazonSesTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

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

    public function testIdleBucketDoesNotAllowAnInitialBurst(): void
    {
        $bucket = $this->createBucket(20.0, microtime(true) - 60.0);

        try {
            $started = hrtime(true);
            $this->acquireTokens($bucket, 2, 20);

            $this->assertGreaterThanOrEqual(0.09, (hrtime(true) - $started) / 1_000_000_000);
        } finally {
            unlink($bucket);
        }
    }

    public function testExistingReservationsDelayTheNextSubmission(): void
    {
        $started = hrtime(true);
        $bucket = $this->createBucket(-2.0, microtime(true));

        try {
            $this->acquireTokens($bucket, 2, 20);

            $this->assertGreaterThanOrEqual(0.18, (hrtime(true) - $started) / 1_000_000_000);
        } finally {
            unlink($bucket);
        }
    }

    public function testConcurrentWorkersShareTheConfiguredRate(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Process control and socket pairs are needed to exercise concurrent workers.');
        }

        $bucket = $this->createBucket(20.0, microtime(true) - 60.0);
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if (0 === $pid) {
            fclose($sockets[0]);
            // Both workers start from the same idle bucket after the parent releases this barrier.
            fread($sockets[1], 1);
            $this->acquireTokens($bucket, 2, 20);
            fwrite($sockets[1], (string) hrtime(true));
            fclose($sockets[1]);
            exit(0);
        }

        fclose($sockets[1]);
        stream_set_timeout($sockets[0], 5);

        try {
            $started = hrtime(true);
            fwrite($sockets[0], '1');
            $this->acquireTokens($bucket, 2, 20);
            $parentFinished = hrtime(true);
            $childFinished = stream_get_contents($sockets[0]);
            pcntl_waitpid($pid, $status);

            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertNotSame('', $childFinished);
            $firstFinished = min($parentFinished, (int) $childFinished);
            $lastFinished = max($parentFinished, (int) $childFinished);
            $this->assertGreaterThanOrEqual(0.09, ($firstFinished - $started) / 1_000_000_000);
            $this->assertGreaterThanOrEqual(0.18, ($lastFinished - $started) / 1_000_000_000);
        } finally {
            fclose($sockets[0]);
            unlink($bucket);
        }
    }

    private function createBucket(float $tokens, float $lastTime): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ses-rate-test-');
        file_put_contents($path, json_encode(['tokens' => $tokens, 'last_time' => $lastTime]));

        return $path;
    }

    private function acquireTokens(string $bucket, int $tokens, int $rate): void
    {
        $reflection = new \ReflectionClass(AmazonSesTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($transport, new NullLogger());
        $reflection->getMethod('acquireTokens')->invoke($transport, $bucket, $tokens, $rate);
    }

    public function testTotalBatchFailureIsRetriedByMessenger(): void
    {
        $transport = $this->createTransportWithLogger(new NullLogger());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('SES rejected all 2 recipients of this batch after inline retry.');

        $this->invokeProcessFailures($transport, ['first@example.com', 'second@example.com'], 2);
    }

    public function testPartialBatchFailureIsLoggedWithoutRetryingAcceptedRecipients(): void
    {
        $logger = new class extends NullLogger {
            /** @var array<int, array{level: mixed, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };
        $transport = $this->createTransportWithLogger($logger);

        $this->invokeProcessFailures($transport, ['failed@example.com'], 2);

        $this->assertSame([
            ['level' => 'error', 'message' => '1 of 2 recipients failed after inline retry: failed@example.com'],
        ], $logger->records);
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

    /**
     * @param string[] $failures
     */
    private function invokeProcessFailures(AmazonSesTransport $transport, array $failures, int $attempted): void
    {
        $method = new \ReflectionMethod(AmazonSesTransport::class, 'processFailures');
        $method->invoke($transport, $failures, $attempted);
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
