<?php
/*
 * @copyright       (c) 2024. e-tailors IP B.V. All rights reserved
 * @author          Paul Maas <p.maas@e-tailors.com>
 *
 * @link            https://www.e-tailors.com
 */

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Mailer\Transport;

use Aws\CommandPool;
use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Mailer\Transport\TokenTransportInterface;
use Mautic\EmailBundle\Mailer\Transport\TokenTransportTrait;
use MauticPlugin\AmazonSesBundle\Helper\MauticEmailId;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RateLimitUnavailableException;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RedisTokenBucket;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Mautic\EmailBundle\Entity\Email as MauticEmailEntity;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\PathsHelper;
use Symfony\Component\Mailer\Envelope;

class AmazonSesTransport extends AbstractTransport implements TokenTransportInterface
{
    use TokenTransportTrait;

    /**
     * DSN constant.
     */
    public const MAUTIC_AMAZONSES_API_SCHEME = 'mautic+ses+api';

    /**
     * Amazon region constants.
     */
    public const AMAZON_REGION = [
        'us-east-1'      => 'us-east-1',
        'us-east-2'      => 'us-east-2',
        'us-west-2'      => 'us-west-2',
        'af-south-1'     => 'af-south-1',
        'ap-south-1'     => 'ap-south-1',
        'ap-northeast-2' => 'ap-northeast-2',
        'ap-southeast-1' => 'ap-southeast-1',
        'ap-southeast-2' => 'ap-southeast-2',
        'ap-northeast-1' => 'ap-northeast-1',
        'ca-central-1'   => 'ca-central-1',
        'eu-central-1'   => 'eu-central-1',
        'eu-central-2'   => 'eu-central-2',
        'eu-west-1'      => 'eu-west-1',
        'eu-west-2'      => 'eu-west-2',
        'eu-west-3'      => 'eu-west-3',
        'eu-north-1'     => 'eu-north-1',
        'sa-east-1'      => 'sa-east-1',
        'us-gov-west-1'  => 'us-gov-west-1',
        'us-west-1'      => 'us-west-1',
    
    ];

    /**
     *  Header key contstants.
     */
    public const STD_HEADER_KEYS = [
       'MIME-Version',
       'received',
       'dkim-signature',
       'Content-Type',
       'Content-Transfer-Encoding',
       'To',
       'From',
       'Subject',
       'Reply-To',
       'CC',
       'BCC',
    ];

    private const SES_MAX_ADDRESS_LENGTH = 320;

    private $enableTemplate;
    private $entityManager;
    private PathsHelper $pathsHelper;
    private MauticMessage $message;
    private Envelope $envelope;

    private SesV2Client $client;
    private EventDispatcherInterface $dispatcher;
    private LoggerInterface $logger;

    private array $settings;

    public function __construct(
        SesV2Client $amazonclient,
        EntityManagerInterface $entityManager,
        PathsHelper $pathsHelper,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        $settings = [],
        private ?RedisTokenBucket $redisTokenBucket = null,
    ) {
        parent::__construct($dispatcher, $logger);
        $this->logger     = $logger;
        $this->client     = $amazonclient;
        $this->dispatcher = $dispatcher;
        $this->entityManager = $entityManager;
        $this->pathsHelper = $pathsHelper;
        $this->settings   = $settings;

        /*
         * Since symfony/mailer is transactional by default, we need to set the max send rate to 1
         * to avoid sending multiple emails at once.
         * We are getting tokinzed emails, so there will be MaxSendRate emails per call
         * Mailer should process tokinzed emails one by one
         * This transport SHOULD NOT RUN IN PARALLEL.
         */
        $this->setMaxPerSecond(1);
    }

    public function __toString(): string
    {

        try {
            $credentials = $this->getCredentials();
        } catch (\Exception $exception) {
            $credentials = new Credentials('', '');
        }

        $parameters = http_build_query(['region' => $this->client->getRegion()]);

        return sprintf('mautic+ses+api://%s@%s', $credentials->getAccessKeyId(), $parameters);
    }

    protected function doSend(SentMessage $message): void
    {
        $this->logger->debug('inDosendfunction');

        $failures   = [];
        $attempted  = 0;
        $lastReason = null;

        try {
            $email = $message->getOriginalMessage();

            // Ensure the message is an instance of MauticMessage
            if (!$email instanceof MauticMessage) {
                throw new \Exception('Message must be an instance of '.MauticMessage::class);
            }

            $this->message = $email;
            $this->envelope = $message->getEnvelope();

            // Handle attachment or non-template emails
            if ($email->getAttachments() || !$this->enableTemplate) {
                $this->logger->debug('attachments OR NOT template');
                $this->logger->debug('sendrate:' . $this->settings['maxSendRate']);

                $commands = [];
                foreach ($this->convertMessageToRawPayload() as $payload) {
                    $commands[] = $this->client->getCommand('sendEmail', $payload);
                }
                $attempted = count($commands);

                // Send in micro-batches with shared token bucket for cross-worker rate limiting.
                // Lock held only ~30µs (file read/write), NOT during API call.
                // Workers send in parallel — the bucket ensures combined rate across
                // all workers never exceeds the SES limit. Set ratelimit to the full
                // SES account limit (e.g. 70) regardless of worker count.
                $rate = max(1, (int) ($this->settings['maxSendRate'] ?? 14));
                $microBatchSize = max(1, (int) ceil($rate / 10));
                $batches = array_chunk($commands, $microBatchSize);
                $bucketFile = $this->pathsHelper->getSystemPath('cache', true) . '/ses_token_bucket.json';
                $inlineRetries = max(0, (int) ($this->settings['inlineRetries'] ?? 3));

                // A failed batch alone does not make requeuing unsafe. Track SES acceptance, including retries.
                $isPartlySent = false;
                $markSent = static function () use (&$isPartlySent): void {
                    $isPartlySent = true;
                };

                foreach ($batches as $batchCommands) {
                    $batchFailures = [];

                    // Acquire tokens — brief lock (~30µs), then send with NO lock held
                    if (null === $this->redisTokenBucket) {
                        $this->acquireTokens($bucketFile, count($batchCommands), $rate);
                    } else {
                        $this->redisTokenBucket->acquire(count($batchCommands), $rate, $isPartlySent);
                    }

                    $pool = new CommandPool($this->client, $batchCommands, [
                        'concurrency' => count($batchCommands),
                        'fulfilled' => $markSent,
                        'rejected' => function (\Throwable $reason, $iteratorId) use ($batchCommands, &$batchFailures) {
                            $batchFailures[] = ['command' => $batchCommands[$iteratorId], 'reason' => $reason];
                            $data = $batchCommands[$iteratorId]->toArray();
                            $this->logger->error('Rejected: message to '.implode(',', $data['Destination']['ToAddresses']));
                            $this->logger->error('AWS SES Error: '.$this->describeFailure($reason));
                        },
                    ]);

                    $promise = $pool->promise();
                    $promise->wait();

                    // Inline retry for transient SES failures only (no answer, 5xx, throttling)
                    if (!empty($batchFailures)) {
                        $initialFailCount  = count($batchFailures);
                        $permanentFailures = [];
                        $retryDelay = 1000000;
                        for ($attempt = 1; $attempt <= $inlineRetries && !empty($batchFailures); $attempt++) {
                            // A permanent error fails the same way again, so it is not retried.
                            foreach ($batchFailures as $index => $failure) {
                                if (!$this->isTransientFailure($failure['reason'])) {
                                    $permanentFailures[] = $failure;
                                    unset($batchFailures[$index]);
                                }
                            }
                            if (empty($batchFailures)) {
                                break;
                            }

                            $this->logger->error(sprintf(
                                '%d SES sends failed, inline retry %d/%d after %dms',
                                count($batchFailures), $attempt, $inlineRetries, $retryDelay / 1000
                            ));
                            $this->sleepBeforeRetry($retryDelay);
                            $retryDelay *= 2;

                            $retryCommands = array_column($batchFailures, 'command');
                            $this->redisTokenBucket?->acquire(count($retryCommands), $rate, $isPartlySent);
                            $batchFailures = [];
                            $retryPool = new CommandPool($this->client, $retryCommands, [
                                'concurrency' => count($retryCommands),
                                'fulfilled' => $markSent,
                                'rejected' => function (\Throwable $reason, $iteratorId) use ($retryCommands, &$batchFailures) {
                                    $batchFailures[] = ['command' => $retryCommands[$iteratorId], 'reason' => $reason];
                                    $data = $retryCommands[$iteratorId]->toArray();
                                    $this->logger->error(sprintf(
                                        'Retry rejected: %s — %s',
                                        $data['Destination']['ToAddresses'][0],
                                        $this->describeFailure($reason)
                                    ));
                                },
                            ]);
                            $retryPool->promise()->wait();

                            if (empty($batchFailures)) {
                                $this->logger->error(sprintf(
                                    'All %d recovered on retry %d/%d',
                                    count($retryCommands), $attempt, $inlineRetries
                                ));
                                break;
                            }
                        }

                        $batchFailures = array_merge($permanentFailures, $batchFailures);
                        $recovered     = $initialFailCount - count($batchFailures);
                        if ($recovered > 0) {
                            $this->logger->error(sprintf(
                                '%d/%d recovered by inline retry, %d permanently failed',
                                $recovered, $initialFailCount, count($batchFailures)
                            ));
                        }
                        foreach ($batchFailures as $failure) {
                            $data       = $failure['command']->toArray();
                            $failures[] = $data['Destination']['ToAddresses'][0];
                            $lastReason = $failure['reason'];
                        }
                    }
                }
            }
        } catch (AwsException $exception) {
            throw new TransportException(sprintf('Unable to send an email: %s.', $this->describeFailure($exception)), 0, $exception);
        } catch (RateLimitUnavailableException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            $this->logger->info($exception);
            throw new TransportException(sprintf('Unable to send an email: %s .', $exception->getMessage()), 0, $exception);
        }

        // Outside the try block, so its exception keeps the SES error as its direct cause.
        $this->processFailures($failures, $attempted, $lastReason);
    }

    /**
     * Returns the message currently being converted into SES payloads.
     */
    protected function getMessage(): MauticMessage
    {
        return $this->message;
    }

    /**
     * Returns the envelope for the message currently being sent.
     */
    protected function getEnvelope(): Envelope
    {
        return $this->envelope;
    }

    /**
     * Convert MauticMessage to JSON payload that works with RAW sends.
     *
     * @return \Generator<array<string, mixed>>
     */
    public function convertMessageToRawPayload(): \Generator
    {
        $metadata = $this->getMetadata();

        $payload = [];
        if (empty($metadata)) {
            $sentMessage = clone $this->message;
            $this->logger->debug('No metadata found, sending email as raw');
            // Update From Address dynamically
            $this->updateEmailFields($sentMessage);
            $this->dropUnsafeDisplayNames($sentMessage);

            $this->addSesHeaders($payload, $sentMessage, []);
            $payload['Content'] = [
                'Raw' => [
                    'Data' => $sentMessage->toString(),
                ],
            ];
            $payload['Destination'] = [
                'ToAddresses'  => $this->stringifyAddresses($sentMessage->getTo()),
                'CcAddresses'  => $this->stringifyAddresses($sentMessage->getCc()),
                'BccAddresses' => $this->stringifyAddresses($sentMessage->getBcc()),
            ];
            yield $payload;
            $payload = [];

        } else {

            /**
             * This message is a tokenzied message, SES API does not support tokens in Raw Emails
             * We need to create a new message for each recipient.
             */
            foreach ($metadata as $recipient => $mailData) {
                $sentMessage = clone $this->message;
                $sentMessage->clearMetadata();
                $sentMessage->updateLeadIdHash($mailData['hashId']);
                $sentMessage->to(new Address($recipient, $mailData['name'] ?? ''));

                // Sort tokens to ensure the same order in the email =)
                $sortedTokens = $mailData['tokens'];
                ksort($sortedTokens);
                $mauticTokens = array_keys($sortedTokens);
                MailHelper::searchReplaceTokens($mauticTokens, $sortedTokens, $sentMessage);

                // Update From Address dynamically
                $this->updateEmailFields($sentMessage, $mailData);
                $this->dropUnsafeDisplayNames($sentMessage);
                $this->addSesHeaders($payload, $sentMessage, $mailData);
                $payload['Destination'] = [
                    'ToAddresses'  => $this->stringifyAddresses($sentMessage->getTo()),
                    'CcAddresses'  => $this->stringifyAddresses($sentMessage->getCc()),
                    'BccAddresses' => $this->stringifyAddresses($sentMessage->getBcc()),
                ];
                $payload['Content'] = [
                    'Raw' => [
                        'Data' => $sentMessage->toString(),
                    ],
                ];
                yield $payload;
                $payload = [];
            }
        }
    }

    /**
     * Removes the display names SES would reject from the To, Cc and Bcc recipients.
     *
     * @param MauticMessage $message the message to be sent
     *
     * @return void
     */
    private function dropUnsafeDisplayNames(MauticMessage $message): void
    {
        $safe = fn (array $addresses): array => array_map($this->sesSafeAddress(...), $addresses);

        if ($message->getTo() !== ($to = $safe($message->getTo()))) {
            $message->to(...$to);
        }

        if ($message->getCc() !== ($cc = $safe($message->getCc()))) {
            $message->cc(...$cc);
        }

        if ($message->getBcc() !== ($bcc = $safe($message->getBcc()))) {
            $message->bcc(...$bcc);
        }
    }

    /**
     * Returns the address without its display name when SES would reject it.
     *
     * @param Address $address the recipient address
     *
     * @return Address the address SES accepts
     */
    private function sesSafeAddress(Address $address): Address
    {
        $name = $address->getName();

        if ('' === $name) {
            return $address;
        }

        if (str_contains($name, '\\')
            || strlen($address->toString()) > self::SES_MAX_ADDRESS_LENGTH
            || strlen((new MailboxListHeader('To', [$address]))->getBodyAsString()) > self::SES_MAX_ADDRESS_LENGTH
        ) {
            return new Address($address->getAddress());
        }

        return $address;
    }

    /**
     * Add SES supported headers to the payload.
     *
     * @param array<string, mixed> $payload
     * @param MauticMessage        $sentMessage the message to be sent
     */
    private function addSesHeaders(&$payload, MauticMessage &$sentMessage, array $mailData): void
    {
        $fromAddress = $sentMessage->getFrom()[0];
        $encodedName = $fromAddress->getEncodedName();
        $payload['FromEmailAddress'] = $encodedName !== ''
            ? "$encodedName <{$fromAddress->getEncodedAddress()}>"
            : $fromAddress->getEncodedAddress();

        $payload['ReplyToAddresses'] = $this->stringifyAddresses($this->setReplyTo($sentMessage));

        foreach ($sentMessage->getHeaders()->all() as $header) {
            if (0 === strcasecmp($header->getName(), MauticEmailId::HEADER_NAME)) {
                MauticEmailId::addToSesPayload($payload, $header->getBodyAsString());

                continue;
            }

            if ($header instanceof MetadataHeader) {
                $payload['EmailTags'][] = ['Name' => $header->getKey(), 'Value' => $header->getValue()];
            } else {
                switch ($header->getName()) {
                    case 'X-SES-FEEDBACK-FORWARDING-EMAIL-ADDRESS':
                        $payload['FeedbackForwardingEmailAddress'] = $header->getBodyAsString();
                        $sentMessage->getHeaders()->remove($header->getName());
                        break;
                    case 'X-SES-FEEDBACK-FORWARDING-EMAIL-ADDRESS-IDENTITYARN':
                        $payload['FeedbackForwardingEmailAddressIdentityArn'] = $header->getBodyAsString();
                        $sentMessage->getHeaders()->remove($header->getName());
                        break;
                    case 'X-SES-FROM-EMAIL-ADDRESS-IDENTITYARN':
                        $payload['FromEmailAddressIdentityArn'] = $header->getBodyAsString();
                        $sentMessage->getHeaders()->remove($header->getName());
                        break;
                    case 'List-Unsubscribe':
                        $sentMessage->getHeaders()->remove($header->getName());
                        if(!empty($mailData) && isset($mailData['tokens']['{unsubscribe_url}'])){
                            $sentMessage->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$mailData['tokens']['{unsubscribe_url}'].'>');
                        }
                        break;
                        /*
                         * https://docs.aws.amazon.com/aws-sdk-php/v3/api/api-sesv2-2019-09-27.html#sendemail
                         * ListManagementOptions is stopped intentionally because Mautic is managing this.
                         */
                    case 'X-SES-CONFIGURATION-SET':
                        $payload['ConfigurationSetName'] = $header->getBodyAsString();
                        $sentMessage->getHeaders()->remove($header->getName());
                        break;
                }
            }
        }
    }

    /**
     * @param string[]        $failures   recipients whose send failed
     * @param \Throwable|null $lastReason error of the last failed send
     */
    private function processFailures(array $failures, int $attempted = 0, ?\Throwable $lastReason = null): void
    {
        if (empty($failures)) {
            return;
        }

        // A total failure cannot duplicate a successful delivery, so surface it
        // to Messenger for retry instead of silently losing the whole batch.
        if ($attempted > 0 && count($failures) >= $attempted) {
            $message = sprintf('Unable to send an email: All %d sends failed for this batch.', count($failures));
            if (null !== $lastReason) {
                $message .= ' Last error: '.$this->describeFailure($lastReason);
            }

            throw new TransportException($message, 0, $lastReason);
        }

        // Partial failure must not retry the complete envelope because that would
        // resend every recipient that SES already accepted.
        $this->logger->error(sprintf(
            '%d of %d recipients failed: %s',
            count($failures),
            $attempted,
            implode(', ', $failures)
        ));

        // Mautic 7.3 writes email_stats.date_handover from SentMessageEvent for
        // every tracking hash still on this message. SES can accept part of a
        // batch and reject the rest, so the rejected recipients have to be
        // removed first or they would be marked handed over as well.
        // Stat::getDateHandover() arrives with that column. This plugin also
        // supports Mautic 5, 6 and 7.0–7.2, which do not have the column, so
        // the metadata is left as it is there.
        if ($this->mauticStampsDateHandover()) {
            $this->dropRejectedRecipientMetadata($failures);
        }
    }

    /**
     * Tells whether this Mautic stamps email_stats.date_handover.
     * The column and Stat::getDateHandover() exist from Mautic 7.3.
     */
    protected function mauticStampsDateHandover(): bool
    {
        return method_exists(Stat::class, 'getDateHandover');
    }

    /**
     * @param array<string|int, mixed> $failures
     */
    private function dropRejectedRecipientMetadata(array $failures): void
    {
        if (!isset($this->message)) {
            return;
        }

        $failed = [];
        foreach ($failures as $failure) {
            if (!is_string($failure) || '' === $failure) {
                continue;
            }
            $failed[strtolower($this->emailFromAddress($failure))] = true;
        }

        $metadata = $this->message->getMetadata();
        // SES failures carry encoded addresses (punycode domain), so compare metadata keys in the same form.
        $isRejected = static fn (string $recipient): bool => isset($failed[strtolower((new Address($recipient))->getEncodedAddress())]);

        $kept = [];
        foreach ($metadata as $recipient => $mailData) {
            if (!$isRejected((string) $recipient) && is_array($mailData)) {
                $kept[$recipient] = $mailData;
            }
        }

        if (count($kept) === count($metadata)) {
            return;
        }

        $rejectedHashes = [];
        foreach ($metadata as $recipient => $mailData) {
            if (!is_array($mailData) || !$isRejected((string) $recipient)) {
                continue;
            }
            if (!empty($mailData['hashId']) && is_string($mailData['hashId'])) {
                $rejectedHashes[$mailData['hashId']] = true;
            }
        }

        $this->message->clearMetadata();
        foreach ($kept as $recipient => $mailData) {
            $this->message->addMetadata((string) $recipient, $mailData);
        }

        $leadHash = $this->message->getLeadIdHash();
        if (is_string($leadHash) && isset($rejectedHashes[$leadHash])) {
            $this->message->updateLeadIdHash(null);
        }
    }

    private function emailFromAddress(string $address): string
    {
        if (preg_match('/<([^>]+)>/', $address, $matches)) {
            return trim($matches[1]);
        }

        return trim($address);
    }

    /**
     * Waits before an inline retry. Tests override it to skip the delay.
     */
    protected function sleepBeforeRetry(int $microseconds): void
    {
        usleep($microseconds);
    }

    /**
     * Tells if a failed SES call may succeed when retried: no answer, HTTP 5xx or throttling.
     * Matches describeFailure(): a call without a response counts as "no answer".
     */
    private function isTransientFailure(\Throwable $reason): bool
    {
        if (!$reason instanceof AwsException) {
            return false;
        }

        // The SDK sets this flag on errors it treats as retryable once its own attempts are used up.
        if ($reason->isMaxRetriesExceeded() || $reason->isConnectionError() || null === $reason->getResponse()) {
            return true;
        }

        // Fallback when the SDK did not set the flag: SDK "retries" set to 0, or the retry
        // quota of the SDK "standard" mode ran out.
        $status = (int) $reason->getStatusCode();

        return 429 === $status
            || $status >= 500
            || in_array($reason->getAwsErrorCode(), ['ThrottlingException', 'LimitExceededException'], true);
    }

    /**
     * Describes a failed SES call: either SES answered with an error, or no answer arrived.
     */
    private function describeFailure(\Throwable $reason): string
    {
        if (!$reason instanceof AwsException) {
            return $reason->getMessage();
        }

        if ($reason->isConnectionError() || null === $reason->getResponse()) {
            return sprintf('no answer from SES (connection error or timeout): %s', $reason->getMessage());
        }

        return sprintf(
            'SES answered with HTTP %d %s: %s',
            $reason->getStatusCode(),
            $reason->getAwsErrorCode() ?? 'unknown error code',
            $reason->getAwsErrorMessage() ?: $reason->getMessage()
        );
    }

    /**
     * @return array|\string[][]
     */
    public function getMetadata()
    {
        return ($this->message instanceof MauticMessage) ? $this->message->getMetadata() : [];
    }

    protected function getCredentials()
    {
        return $this->client->getCredentials()->wait();
    }

    public function getMaxBatchLimit(): int
    {
        // High batch limit so each Messenger message has many contacts.
        // Actual send rate is controlled by micro-batch pacing in doSend().
        $rate = (int) ($this->settings['maxSendRate'] ?? 14);
        $multiplier = (int) ($this->settings['batchMultiplier'] ?? 10);
        return $rate * $multiplier;
    }

    /**
     * Acquire tokens from a shared file-based token bucket.
     * Lock is held only during file read/write (~30µs), NOT during API calls.
     * Workers sleep outside the lock when tokens are unavailable.
     */
    private function acquireTokens(string $bucketFile, int $tokens, int $rate): void
    {
        while (true) {
            $fh = @fopen($bucketFile, 'c+');
            if (false === $fh) {
                $message = sprintf(
                    'Unable to open SES rate limit token bucket file "%s". Please verify that the Mautic cache directory is writable by the web server/PHP user.',
                    $bucketFile
                );
                $this->logger->error($message);

                throw new TransportException($message);
            }

            if (!flock($fh, LOCK_EX)) {
                fclose($fh);
                $message = sprintf('Unable to lock SES rate limit token bucket file "%s".', $bucketFile);
                $this->logger->error($message);

                throw new TransportException($message);
            }

            $data = fread($fh, 256);
            $bucket = $data ? json_decode($data, true) : null;
            $now = microtime(true);

            if (!$bucket || !isset($bucket['tokens'], $bucket['last_time'])) {
                $bucket = ['tokens' => 0.0, 'last_time' => $now];
            }

            // Refill tokens based on elapsed time, cap at rate
            $elapsed = $now - $bucket['last_time'];
            $bucket['tokens'] = min((float) $rate, $bucket['tokens'] + $elapsed * $rate);
            $bucket['last_time'] = $now;

            if ($bucket['tokens'] >= $tokens) {
                $bucket['tokens'] -= $tokens;
                if (!ftruncate($fh, 0)) {
                    flock($fh, LOCK_UN);
                    fclose($fh);
                    $message = sprintf('Unable to truncate SES rate limit token bucket file "%s".', $bucketFile);
                    $this->logger->error($message);

                    throw new TransportException($message);
                }
                rewind($fh);
                if (false === fwrite($fh, json_encode($bucket))) {
                    flock($fh, LOCK_UN);
                    fclose($fh);
                    $message = sprintf('Unable to write SES rate limit token bucket file "%s".', $bucketFile);
                    $this->logger->error($message);

                    throw new TransportException($message);
                }
                flock($fh, LOCK_UN);
                fclose($fh);
                return;
            }

            // Not enough tokens — save current state so next iteration sees elapsed time,
            // then release lock and sleep outside
            $deficit = $tokens - $bucket['tokens'];
            $waitUs = (int) ceil(($deficit / $rate) * 1_000_000);

            if (!ftruncate($fh, 0)) {
                flock($fh, LOCK_UN);
                fclose($fh);
                $message = sprintf('Unable to truncate SES rate limit token bucket file "%s".', $bucketFile);
                $this->logger->error($message);

                throw new TransportException($message);
            }
            rewind($fh);
            if (false === fwrite($fh, json_encode($bucket))) {
                flock($fh, LOCK_UN);
                fclose($fh);
                $message = sprintf('Unable to write SES rate limit token bucket file "%s".', $bucketFile);
                $this->logger->error($message);

                throw new TransportException($message);
            }
            flock($fh, LOCK_UN);
            fclose($fh);

            usleep($waitUs);
        }
    }

    private function getEmailIdFromMetadata(array $metadata): ?int
    {
        foreach ($metadata as $email => $details) {
            if (isset($details['emailId'])) {
                return (int) $details['emailId'];
            }
        }

        return null;
    }

    /**
     * Dynamically sets the From Name and From Email based on email metadata or default settings.
     *
     * @param MauticMessage $email
     * @return void
     * @throws \Exception
     */
    private function updateEmailFields(MauticMessage $email, array $mailData = []): void
    {
        $emailId = $this->getEmailIdFromMetadata($email->getMetadata());
        if ($emailId === null && isset($mailData['emailId'])) {
            $emailId = (int) $mailData['emailId'];
        }

        if ($emailId !== null) {
            $emailEntity = $this->entityManager->getRepository(MauticEmailEntity::class)->find($emailId);
            if ($emailEntity) {
                // Update From Address and Name
                $email = $this->setFrom($email, $emailEntity, $mailData);

                // Add Custom Headers, checking for duplicates
                $customHeaders = $emailEntity->getHeaders();
                if (!empty($customHeaders)) {
                    foreach ($customHeaders as $headerName => $headerValue) {
                        // Check if the header already exists before adding it
                        if (!$email->getHeaders()->has($headerName)) {
                            $email->getHeaders()->addTextHeader($headerName, $headerValue);
                        }
                    }
                }
            }
        }
    }

    private function setFrom(MauticMessage $email, \Mautic\EmailBundle\Entity\Email $emailEntity, array $mailData = []): MauticMessage
    {
        $defaultFrom = $this->envelope->getSender();
        $fallbackFrom = $this->getFallbackFrom($email);
        $entityEmailFrom = $defaultFrom->getAddress();
        $entityNameFrom = $defaultFrom->getName();
        $isFromAddressTokenized = false;
        $isFromNameTokenized = false;

        if (!empty($emailEntity->getFromAddress())) {
            $fromAddress = (string) $emailEntity->getFromAddress();
            $isFromAddressTokenized = $this->isContactFieldTokenized($fromAddress);
            $entityEmailFrom = $this->resolveContactFieldTokens($fromAddress, $mailData);
            if ($this->isContactFieldTokenized($entityEmailFrom)) {
                $entityEmailFrom = $fallbackFrom->getAddress();
            }
        }

        if (!empty($emailEntity->getFromName())) {
            $fromName = (string) $emailEntity->getFromName();
            $isFromNameTokenized = $this->isContactFieldTokenized($fromName);
            $entityNameFrom = $this->resolveContactFieldTokens($fromName, $mailData);
            if ($this->isContactFieldTokenized($entityNameFrom)) {
                $entityNameFrom = $fallbackFrom->getName();
            }
        }

        try {
            $from = new Address($entityEmailFrom, $entityNameFrom);
            $email->from($from);
            if ($isFromAddressTokenized || $isFromNameTokenized) {
                $email->sender($from);
            }
        } catch (\Exception $exception) {
            if (!$isFromAddressTokenized) {
                throw $exception;
            }

            $from = new Address($fallbackFrom->getAddress(), $fallbackFrom->getName());
            $email->from($from);
            $email->sender($from);
        }

        return $email;

    }

    private function getFallbackFrom(MauticMessage $email): Address
    {
        try {
            $from = $email->getFrom();
        } catch (\Exception) {
            return $this->envelope->getSender();
        }

        if (!empty($from) && !$this->isContactFieldTokenized($from[0]->getAddress())) {
            return $from[0];
        }

        return $this->envelope->getSender();
    }

    private function resolveContactFieldTokens(string $value, array $mailData): string
    {
        if (!$this->isContactFieldTokenized($value)) {
            return $value;
        }

        $tokens = $mailData['tokens'] ?? [];

        return preg_replace_callback('/{contactfield=(.*?)}/', function (array $matches) use ($tokens, $mailData): string {
            if (!empty($tokens[$matches[0]])) {
                return (string) $tokens[$matches[0]];
            }

            $contactValue = $this->getContactFieldValue($matches[1], $mailData);

            return $contactValue !== null && $contactValue !== '' ? (string) $contactValue : $matches[0];
        }, $value) ?? $value;
    }

    private function getContactFieldValue(string $field, array $mailData): mixed
    {
        foreach (['lead', 'contact', 'contactFields', 'fields', 'leadFields', 'data'] as $key) {
            if (isset($mailData[$key]) && is_array($mailData[$key])) {
                $value = $this->getNestedContactFieldValue($field, $mailData[$key]);
                if ($value !== null) {
                    return $value;
                }
            }
        }

        if (array_key_exists($field, $mailData) && !is_array($mailData[$field]) && !is_object($mailData[$field])) {
            return $mailData[$field];
        }

        foreach ($mailData as $key => $value) {
            if ($key === 'tokens' || !is_array($value)) {
                continue;
            }

            $nestedValue = $this->getNestedContactFieldValue($field, $value);
            if ($nestedValue !== null) {
                return $nestedValue;
            }
        }

        return $this->getLeadFieldValue($field, $mailData);
    }

    private function getLeadFieldValue(string $field, array $mailData): mixed
    {
        if (empty($mailData['leadId'])) {
            return null;
        }

        $leadId = (int) $mailData['leadId'];
        $lead = $this->entityManager->getRepository(Lead::class)->find((int) $mailData['leadId']);

        if ($lead instanceof Lead) {
            $value = $lead->getFieldValue($field);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $this->getLeadFieldValueFromDatabase($field, $leadId);
    }

    private function getLeadFieldValueFromDatabase(string $field, int $leadId): mixed
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $field)) {
            return null;
        }

        try {
            $connection = $this->entityManager->getConnection();
            $table = $this->entityManager->getClassMetadata(Lead::class)->getTableName();

            $value = $connection->fetchOne(
                sprintf(
                    'SELECT %s FROM %s WHERE id = :leadId',
                    $connection->quoteIdentifier($field),
                    $connection->quoteIdentifier($table)
                ),
                ['leadId' => $leadId]
            );
        } catch (\Throwable) {
            return null;
        }

        return false !== $value ? $value : null;
    }

    private function getNestedContactFieldValue(string $field, array $data): mixed
    {
        if (array_key_exists($field, $data) && !is_array($data[$field]) && !is_object($data[$field])) {
            return $data[$field];
        }

        foreach ($data as $value) {
            if (!is_array($value)) {
                continue;
            }

            $nestedValue = $this->getNestedContactFieldValue($field, $value);
            if ($nestedValue !== null) {
                return $nestedValue;
            }
        }

        return null;
    }

    private function isContactFieldTokenized(string $value): bool
    {
        return (bool) preg_match('/{contactfield=(.*?)}/', $value);
    }

    private function setReplyTo(MauticMessage $sentMessage): array
    {

        $emailId = $this->getEmailIdFromMetadata($this->message->getMetadata());
        if($emailId !== null){
            $emailEntity = $this->entityManager->getRepository(MauticEmailEntity::class)->find($emailId);
            if($emailEntity){
                $entityReplyTo = $emailEntity->getReplyToAddress();
                if (!empty($entityReplyTo)) {
                    $entityReplyTo = explode(',', $entityReplyTo);
                    foreach ($entityReplyTo as $key => $value) {
                        $entityReplyTo[$key] = new Address($value);
                    }
                    return $entityReplyTo;
                }
            }
        }
        return $sentMessage->getReplyTo();
    }

}
