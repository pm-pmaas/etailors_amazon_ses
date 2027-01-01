<?php
declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Mailer\Factory;

use Aws\Credentials\CredentialProvider;
use Aws\Credentials\Credentials;
use Aws\SesV2\SesV2Client;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Model\TransportCallback;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RedisTokenBucket;
use MauticPlugin\AmazonSesBundle\Mailer\Transport\AmazonSesTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Mautic\CoreBundle\Helper\PathsHelper;

class AmazonSesTransportFactory extends AbstractTransportFactory
{
    const DEFAULT_RATE = 14;
    private const DEFAULT_CONNECT_TIMEOUT = 5.0;
    private const DEFAULT_TIMEOUT = 60.0;
    private const DEFAULT_INLINE_RETRIES = 3;
    private const MAX_RETRY_OPTION = 10;

    /** @var array<string, SesV2Client> Keyed by AWS region. */
    private array $amazonClients = [];
    /** @var array<string, int|null> Keyed by AWS region: the sdk_max_attempts each cached client was built with. */
    private array $amazonClientSdkMaxAttempts = [];
    private TranslatorInterface $translator;
    private PathsHelper $pathsHelper;
    private EntityManagerInterface $entityManager;
    private int $inlineRetries = self::DEFAULT_INLINE_RETRIES;
    private ?RedisTokenBucket $redisTokenBucket = null;

    /**
     * @param string|null $rateLimitDsn Redis address of the shared send limit, null to keep the limit in a file in Mautic's cache folder
     */
    public function __construct(
        TransportCallback $transportCallback,
        EventDispatcherInterface $eventDispatcher,
        TranslatorInterface $translator,
        EntityManagerInterface $entityManager,
        PathsHelper $pathsHelper,
        ?LoggerInterface $logger = null,
        ?string $rateLimitDsn = null
    ) {
        parent::__construct($eventDispatcher, null, $logger);
        $this->translator = $translator;
        $this->entityManager = $entityManager;
        $this->pathsHelper = $pathsHelper;

        if (null !== $rateLimitDsn) {
            $this->redisTokenBucket = new RedisTokenBucket($rateLimitDsn, $logger);
        }
    }

    protected function getSupportedSchemes(): array
    {
        return [AmazonSesTransport::MAUTIC_AMAZONSES_API_SCHEME];
    }

    /**
     * @param Dsn $dsn
     * @return TransportInterface
     */
    public function create(Dsn $dsn): TransportInterface
    {
        if (AmazonSesTransport::MAUTIC_AMAZONSES_API_SCHEME === $dsn->getScheme()) {
            $client = $this->initAmazonClient($dsn);
            $this->inlineRetries = $this->getInlineRetries($dsn);
    
            $manualRate = $dsn->getOption('ratelimit');
    
            $cacheFile = $this->getCachePath();
            $cacheTTL = 3600; // 60 minutes
    
            $cachedRate = $this->getCachedSendRate($cacheFile, $cacheTTL);
    
            // A manual rate limit overrides the SES quota, so there is nothing to fetch.
            if ($manualRate === null && $cachedRate == null) {
                try {
                    $account = $client->getAccount();
                    $fetchedRate = (int)floor($account->get('SendQuota')['MaxSendRate']);
                    $this->saveSendRateToCache($cacheFile, $fetchedRate);
                } catch (\Exception $e) {
                    $this->saveSendRateToCache($cacheFile, self::DEFAULT_RATE);
                    $this->logger?->error(sprintf(
                        'SES quota fetch failed, using %d messages per second. Check that the credentials are valid and allow ses:GetAccount, or set the ratelimit DSN option. %s',
                        self::DEFAULT_RATE,
                        $e->getMessage()
                    ));
                    $fetchedRate = $this->getCachedSendRate($cacheFile, PHP_INT_MAX) ?? null;
                }
            }

            $effectiveRate = (int)($manualRate ?? $cachedRate ?? $fetchedRate ?? self::DEFAULT_RATE);
            $batchMultiplier = (int)($dsn->getOption('batchmultiplier') ?? 10);

            return $this->createTransport($client, $effectiveRate, $batchMultiplier);
        }

        throw new UnsupportedSchemeException($dsn, 'Amazon SES', $this->getSupportedSchemes());
    }

    /**
     * Creates the transport after the SES client and send-rate settings have been resolved.
     */
    protected function createTransport(
        SesV2Client $client,
        int $effectiveRate,
        int $batchMultiplier
    ): TransportInterface {
        return new AmazonSesTransport(
            $client,
            $this->entityManager,
            $this->pathsHelper,
            $this->dispatcher,
            $this->logger,
            ['maxSendRate' => $effectiveRate, 'batchMultiplier' => $batchMultiplier, 'inlineRetries' => $this->inlineRetries],
            $this->redisTokenBucket
        );
    }

    /**
     * Returns the number of inline retries of the transport for a transient send failure.
     */
    private function getInlineRetries(Dsn $dsn): int
    {
        $inlineRetries = $dsn->getOption('inline_retries') ?? self::DEFAULT_INLINE_RETRIES;

        if (false === filter_var($inlineRetries, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_RETRY_OPTION]])) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.inline_retries.invalid', [], 'validators'));
        }

        return (int) $inlineRetries;
    }

    /**
     * Returns the AWS SDK attempts per SES call, or null to keep the SDK default.
     */
    private function getSdkMaxAttempts(Dsn $dsn): ?int
    {
        $sdkMaxAttempts = $dsn->getOption('sdk_max_attempts');

        if (null === $sdkMaxAttempts) {
            return null;
        }

        if (false === filter_var($sdkMaxAttempts, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_RETRY_OPTION]])) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.sdk_max_attempts.invalid', [], 'validators'));
        }

        return (int) $sdkMaxAttempts;
    }

    /**
     * Reads the cached send rate from a file, ensuring safe access with a file lock.
     *
     * @param string $cacheFile
     * @param int $cacheTTL
     * @return int|null
     */
    private function getCachedSendRate(string $cacheFile, int $cacheTTL): ?int
    {
        if (!file_exists($cacheFile)) {
            return null;
        }

        $handle = fopen($cacheFile, 'r');
        if (!$handle || !flock($handle, LOCK_SH)) {
            return null;
        }

        $data = json_decode(fread($handle, filesize($cacheFile)), true);
        flock($handle, LOCK_UN);
        fclose($handle);

        if (!isset($data['maxSendRate'], $data['timestamp'])) {
            return null;
        }

        return (time() - $data['timestamp'] < $cacheTTL)
            ? (int)$data['maxSendRate']
            : null;
    }

    /**
     * Saves the send rate to a cache file with an atomic write operation.
     *
     * @param string $cacheFile
     * @param int $maxSendRate
     * @return void
     */
     private function saveSendRateToCache(string $cacheFile, int $maxSendRate): void
     {
        $cacheDir = dirname($cacheFile);
    
        if (!is_writable($cacheDir)) {
            $this->logger?->error("SES quota cache dir not writable: $cacheDir");
            return;
        }
    
        $tempFile = tempnam($cacheDir, 'ses_');
        if ($tempFile === false) {
            $this->logger?->error("Failed to create temp file in: $cacheDir");
            return;
        }
    
        $jsonData = json_encode([
            'maxSendRate' => $maxSendRate,
            'timestamp' => time()
        ]);
    
        if (@file_put_contents($tempFile, $jsonData) === false) {
            $this->logger?->error("Failed to write SES cache to: $tempFile");
            @unlink($tempFile);
            return;
        }
    
        if (!@chmod($tempFile, 0644)) {
            $this->logger?->warning("Failed to set permissions on temp file: $tempFile");
        }

        if (!@rename($tempFile, $cacheFile)) {
            $this->logger?->error("Failed to move temp SES cache to: $cacheFile");
            @unlink($tempFile);
        } else {
            @chmod($cacheFile, 0644);
        }
     }

    private function getCachePath(): string
    {
        return $this->pathsHelper->getSystemPath('tmp', true) . '/ses_send_quota.json';
    }

    /**
     * @return SesV2Client
     */
    public function getAmazonClient(?string $region = null): SesV2Client
    {
        if ($region !== null) {
            if (!isset($this->amazonClients[$region])) {
                throw new IncompleteDsnException($this->translator->trans('mautic.amazonses.plugin.amazonclient.notset', [], 'validators'));
            }
            return $this->amazonClients[$region];
        }

        if (empty($this->amazonClients)) {
            throw new IncompleteDsnException($this->translator->trans('mautic.amazonses.plugin.amazonclient.notset', [], 'validators'));
        }

        return reset($this->amazonClients);
    }

    /**
     * @param Dsn $dsn
     * @param \Countable|null $handler
     * @return SesV2Client
     */
    public function initAmazonClient(Dsn $dsn, ?\Countable $handler = null): SesV2Client
    {
        $dsn_user = $dsn->getUser();
        if (null === $dsn_user) {
            throw new IncompleteDsnException($this->translator->trans('mautic.amazonses.plugin.user.empty', [], 'validators'));
        }

        $dsn_password = $dsn->getPassword();

        $dsn_password = $this->sanitizePassword($dsn_password);

        if (null === $dsn_password) {
            throw new IncompleteDsnException($this->translator->trans('mautic.amazonses.plugin.password.empty', [], 'validators'));
        }

        if (!$dsn_region = $dsn->getOption('region')) {
            throw new IncompleteDsnException($this->translator->trans('mautic.amazonses.plugin.region.empty', [], 'validators'));
        }

        if (!array_key_exists($dsn_region, AmazonSesTransport::AMAZON_REGION)) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.region.invalid', [], 'validators'));
        }

        $ratelimit = $dsn->getOption('ratelimit');
        if (null !== $ratelimit and !is_numeric($dsn->getOption('ratelimit'))) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.ratelimit.invalid', [], 'validators'));
        }

        $sdkMaxAttempts = $this->getSdkMaxAttempts($dsn);

        // Reuse the cached client of this region only when it has the same SDK retry setting.
        if (!isset($this->amazonClients[$dsn_region])
            || !array_key_exists($dsn_region, $this->amazonClientSdkMaxAttempts)
            || $this->amazonClientSdkMaxAttempts[$dsn_region] !== $sdkMaxAttempts
        ) {
            $config = $this->getAmazonClientConfig($dsn, $dsn_user, $dsn_password, $dsn_region);

            if ($handler) {
                $config['handler'] = $handler;
            }

            $this->amazonClients[$dsn_region]              = new SesV2Client($config);
            $this->amazonClientSdkMaxAttempts[$dsn_region] = $sdkMaxAttempts;
        }

        return $this->amazonClients[$dsn_region];
    }

    protected function getAmazonClientConfig(Dsn $dsn, string $dsn_user = '', string $dsn_password = '', string $dsn_region = ''): array
    {
        $connectTimeout = $dsn->getOption('connect_timeout') ?? self::DEFAULT_CONNECT_TIMEOUT;
        $timeout = $dsn->getOption('timeout') ?? self::DEFAULT_TIMEOUT;

        if (!is_numeric($connectTimeout)) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.connect_timeout.invalid', [], 'validators'));
        }

        if (!is_numeric($timeout)) {
            throw new InvalidArgumentException($this->translator->trans('mautic.amazonses.plugin.timeout.invalid', [], 'validators'));
        }

        $sdkMaxAttempts = $this->getSdkMaxAttempts($dsn);

        $config = [
            'version'     => 'latest',
            'credentials' => CredentialProvider::fromCredentials(new Credentials($dsn_user, $dsn_password)),
            'region'      => $dsn_region ?: $dsn->getOption('region'),
            'use_aws_shared_config_files' => false,
            'http' => [
                'connect_timeout' => (float)$connectTimeout,
                'timeout' => (float)$timeout,
            ],
        ];

        // Without the option the SDK keeps its own default (3 attempts).
        if (null !== $sdkMaxAttempts) {
            $config['retries'] = ['mode' => 'legacy', 'max_attempts' => $sdkMaxAttempts];
        }

        return $config;
    }

    /**
     * Sanitize the password by stripping out unwanted characters like HTML icons.
     *
     * @param string $password
     * @return string
     */
    private function sanitizePassword(string $password): string
    {
        // Strip HTML tags and any encoded entities.
        $cleanPassword = strip_tags($password);

        // Optionally, remove other unwanted characters, e.g., non-printable ASCII.
        // This regular expression will strip any non-ASCII characters.
        $cleanPassword = preg_replace('/[^\x20-\x7E]/', '', $cleanPassword);

        // Trim extra spaces that might get inserted accidentally.
        return trim($cleanPassword);
    }
}