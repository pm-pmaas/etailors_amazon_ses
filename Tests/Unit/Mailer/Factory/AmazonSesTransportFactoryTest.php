<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Factory;

use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\EmailBundle\Model\TransportCallback;
use MauticPlugin\AmazonSesBundle\Mailer\Factory\AmazonSesTransportFactory;
use MauticPlugin\AmazonSesBundle\Mailer\RateLimit\RedisTokenBucket;
use MauticPlugin\AmazonSesBundle\Mailer\Transport\AmazonSesTransport;
use MauticPlugin\AmazonSesBundle\Tests\Unit\Mailer\Transport\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Contracts\Translation\TranslatorInterface;

class AmazonSesTransportFactoryTest extends TestCase
{
    public function testTransportCreationCanBeExtended(): void
    {
        $method = new \ReflectionMethod(AmazonSesTransportFactory::class, 'createTransport');

        $this->assertTrue($method->isProtected());
    }

    /**
     * @dataProvider providePasswords
     */
    #[DataProvider('providePasswords')]
    public function testSanitizePassword(string $input, string $expected): void
    {
        $reflection = new \ReflectionClass(AmazonSesTransportFactory::class);
        $factory = $reflection->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod(AmazonSesTransportFactory::class, 'sanitizePassword');
        $ref->setAccessible(true);

        $result = $ref->invoke($factory, $input);

        $this->assertSame($expected, $result);
    }

    public static function providePasswords(): array
    {
        return [
            'html tags removed' => ['<b>password</b>', 'password'],
            'non ascii removed' => ['<i>pässwörd&nbsp;</i>', 'psswrd&nbsp;'],
        ];
    }

    public function testAmazonClientConfiguresDefaultHttpTimeouts(): void
    {
        $config = $this->getAmazonClientConfig([
            'region' => 'eu-west-1',
        ]);

        $this->assertSame(5.0, $config['http']['connect_timeout'] ?? null);
        $this->assertSame(60.0, $config['http']['timeout'] ?? null);
    }

    public function testAmazonClientConfiguresCustomHttpTimeouts(): void
    {
        $config = $this->getAmazonClientConfig([
            'region' => 'eu-west-1',
            'connect_timeout' => '2.5',
            'timeout' => '45',
        ]);

        $this->assertSame(2.5, $config['http']['connect_timeout'] ?? null);
        $this->assertSame(45.0, $config['http']['timeout'] ?? null);
    }

    public function testAmazonClientKeepsSdkRetryDefault(): void
    {
        $config = $this->getAmazonClientConfig(['region' => 'eu-west-1']);

        $this->assertArrayNotHasKey('retries', $config);
    }

    public function testAmazonClientConfiguresSdkMaxAttempts(): void
    {
        $config = $this->getAmazonClientConfig(['region' => 'eu-west-1', 'sdk_max_attempts' => '1']);

        $this->assertSame(['mode' => 'legacy', 'max_attempts' => 1], $config['retries'] ?? null);
    }

    /**
     * @dataProvider provideInvalidSdkMaxAttempts
     */
    #[DataProvider('provideInvalidSdkMaxAttempts')]
    public function testInvalidSdkMaxAttemptsIsRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mautic.amazonses.plugin.sdk_max_attempts.invalid');

        $this->getAmazonClientConfig(['region' => 'eu-west-1', 'sdk_max_attempts' => $value]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideInvalidSdkMaxAttempts(): array
    {
        return [
            'zero'     => ['0'],
            'too high' => ['11'],
            'negative' => ['-1'],
            'decimal'  => ['1.5'],
            'text'     => ['abc'],
            'empty'    => [''],
        ];
    }

    /**
     * @dataProvider provideValidInlineRetries
     */
    #[DataProvider('provideValidInlineRetries')]
    public function testInlineRetriesOption(?string $value, int $expected): void
    {
        $options = null === $value ? [] : ['inline_retries' => $value];

        $this->assertSame($expected, $this->invokeGetInlineRetries($options));
    }

    /**
     * @return array<string, array{?string, int}>
     */
    public static function provideValidInlineRetries(): array
    {
        return [
            'default' => [null, 3],
            'zero'    => ['0', 0],
            'custom'  => ['5', 5],
            'maximum' => ['10', 10],
        ];
    }

    /**
     * @dataProvider provideInvalidInlineRetries
     */
    #[DataProvider('provideInvalidInlineRetries')]
    public function testInvalidInlineRetriesIsRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mautic.amazonses.plugin.inline_retries.invalid');

        $this->invokeGetInlineRetries(['inline_retries' => $value]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideInvalidInlineRetries(): array
    {
        return [
            'too high' => ['11'],
            'negative' => ['-1'],
            'decimal'  => ['1.5'],
            'text'     => ['abc'],
            'empty'    => [''],
        ];
    }

    /**
     * @dataProvider provideSdkAttempts
     */
    #[DataProvider('provideSdkAttempts')]
    public function testSdkMaxAttemptsReachesTheClient(?string $sdkMaxAttempts, int $expectedCalls): void
    {
        $options = ['region' => 'eu-west-1'];
        if (null !== $sdkMaxAttempts) {
            $options['sdk_max_attempts'] = $sdkMaxAttempts;
        }
        $responses = [];
        for ($i = 0; $i < 5; ++$i) {
            $responses[] = static fn ($command) => new AwsException('Internal failure', $command, ['response' => new Response(500), 'code' => 'InternalFailure']);
        }
        $responses[] = new Result([]);
        $handler     = new MockHandler($responses);

        $client = $this->createFactory()->initAmazonClient($this->dsn($options), $handler);

        try {
            $client->sendEmail(['Content' => ['Raw' => ['Data' => 'raw']]]);
            $this->fail('Expected AwsException.');
        } catch (AwsException) {
            $this->assertCount(6 - $expectedCalls, $handler, sprintf('Expected %d SDK attempts.', $expectedCalls));
        }
    }

    /**
     * @return array<string, array{?string, int}>
     */
    public static function provideSdkAttempts(): array
    {
        return [
            'SDK default' => [null, 3],
            'one attempt' => ['1', 1],
            'four'        => ['4', 4],
        ];
    }

    public function testInvalidSdkMaxAttemptsIsRejectedWhenClientIsCached(): void
    {
        $factory = $this->createFactory();
        $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mautic.amazonses.plugin.sdk_max_attempts.invalid');

        $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1', 'sdk_max_attempts' => 'abc']));
    }

    public function testCachedClientIsRebuiltWhenSdkMaxAttemptsChanges(): void
    {
        $factory = $this->createFactory();
        $first   = $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1']), new MockHandler());
        $handler = new MockHandler([
            static fn ($command) => new AwsException('Internal failure', $command, ['response' => new Response(500), 'code' => 'InternalFailure']),
            static fn ($command) => new AwsException('Internal failure', $command, ['response' => new Response(500), 'code' => 'InternalFailure']),
            new Result([]),
        ]);

        $second = $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1', 'sdk_max_attempts' => '1']), $handler);

        $this->assertNotSame($first, $second);
        try {
            $second->sendEmail(['Content' => ['Raw' => ['Data' => 'raw']]]);
            $this->fail('Expected AwsException.');
        } catch (AwsException) {
            $this->assertCount(2, $handler, 'Expected 1 SDK attempt for the second DSN.');
        }
        $this->assertSame($second, $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1', 'sdk_max_attempts' => '1'])));
    }

    public function testCreatePassesInlineRetriesToTheTransport(): void
    {
        // A fresh cached send quota avoids the SES quota request in create().
        $cacheDir = sys_get_temp_dir().'/ses-factory-test-'.uniqid();
        mkdir($cacheDir);
        file_put_contents($cacheDir.'/ses_send_quota.json', json_encode(['maxSendRate' => 14, 'timestamp' => time()]));
        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getSystemPath')->willReturn($cacheDir);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $factory = new AmazonSesTransportFactory(
            // TransportCallback is final in Mautic 7, so it cannot be mocked. The factory does not use it.
            (new \ReflectionClass(TransportCallback::class))->newInstanceWithoutConstructor(),
            $this->createMock(EventDispatcherInterface::class),
            $translator,
            $this->createMock(EntityManagerInterface::class),
            $pathsHelper,
            new NullLogger()
        );

        try {
            $transport = $factory->create($this->dsn(['region' => 'eu-west-1', 'inline_retries' => '1']));
        } finally {
            unlink($cacheDir.'/ses_send_quota.json');
            rmdir($cacheDir);
        }

        $settings = (new \ReflectionProperty(AmazonSesTransport::class, 'settings'))->getValue($transport);
        $this->assertSame(1, $settings['inlineRetries'] ?? null);
    }

    public function testCreateSkipsQuotaRequestWithManualRatelimit(): void
    {
        $handler = new MockHandler([new Result(['SendQuota' => ['MaxSendRate' => 50]])]);
        $logger  = new RecordingLogger();

        $settings = $this->createWithoutCachedQuota(['region' => 'eu-west-1', 'ratelimit' => '20'], $handler, $logger);

        $this->assertSame(20, $settings['maxSendRate']);
        $this->assertCount(1, $handler, 'GetAccount must not be called.');
        $this->assertSame([], $logger->records);
    }

    public function testCreateExplainsAFailedQuotaRequest(): void
    {
        $handler = new MockHandler([
            static fn ($command) => new AwsException('Access denied', $command, ['code' => 'AccessDeniedException']),
        ]);
        $logger = new RecordingLogger();

        $settings = $this->createWithoutCachedQuota(['region' => 'eu-west-1'], $handler, $logger);

        $this->assertSame(AmazonSesTransportFactory::DEFAULT_RATE, $settings['maxSendRate']);
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('ses:GetAccount', $logger->records[0]['message']);
        $this->assertStringContainsString('ratelimit', $logger->records[0]['message']);
        $this->assertStringContainsString('Access denied', $logger->records[0]['message']);
    }

    /**
     * @dataProvider provideRateLimitAddresses
     */
    #[DataProvider('provideRateLimitAddresses')]
    public function testSendLimitIsKeptInRedisOnlyWithItsAddress(?string $rateLimitDsn, bool $isInRedis): void
    {
        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getSystemPath')->willReturn('/nonexistent-ses-cache-dir');
        $factory = new AmazonSesTransportFactory(
            (new \ReflectionClass(TransportCallback::class))->newInstanceWithoutConstructor(),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(TranslatorInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $pathsHelper,
            new NullLogger(),
            $rateLimitDsn
        );
        $method = new \ReflectionMethod(AmazonSesTransportFactory::class, 'createTransport');
        $client = $factory->initAmazonClient($this->dsn(['region' => 'eu-west-1']));
        $bucket = (new \ReflectionProperty(AmazonSesTransport::class, 'redisTokenBucket'))->getValue($method->invoke($factory, $client, 14, 10));

        $this->assertSame($isInRedis, $bucket instanceof RedisTokenBucket);
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function provideRateLimitAddresses(): array
    {
        return [
            'no address' => [null, false],
            'an address' => ['redis://redis', true],
        ];
    }

    /**
     * @param array<string, string> $options
     *
     * @return array<string, mixed> the settings of the created transport
     */
    private function createWithoutCachedQuota(array $options, MockHandler $handler, RecordingLogger $logger): array
    {
        $cacheDir = sys_get_temp_dir().'/ses-factory-test-'.uniqid();
        mkdir($cacheDir);
        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getSystemPath')->willReturn($cacheDir);
        $factory = new AmazonSesTransportFactory(
            (new \ReflectionClass(TransportCallback::class))->newInstanceWithoutConstructor(),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(TranslatorInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $pathsHelper,
            $logger
        );
        $factory->initAmazonClient($this->dsn($options), $handler);

        try {
            $transport = $factory->create($this->dsn($options));
        } finally {
            array_map('unlink', glob($cacheDir.'/*'));
            rmdir($cacheDir);
        }

        return (new \ReflectionProperty(AmazonSesTransport::class, 'settings'))->getValue($transport);
    }

    private function createFactory(): AmazonSesTransportFactory
    {
        $reflection = new \ReflectionClass(AmazonSesTransportFactory::class);
        $factory    = $reflection->newInstanceWithoutConstructor();
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $reflection->getProperty('translator')->setValue($factory, $translator);

        return $factory;
    }

    /**
     * @param array<string, string> $options
     */
    private function dsn(array $options): Dsn
    {
        return new Dsn('mautic+ses+api', 'default', 'access-key', 'secret-key', null, $options);
    }

    /**
     * @param array<string, string> $options
     */
    private function invokeGetInlineRetries(array $options): int
    {
        $method = new \ReflectionMethod(AmazonSesTransportFactory::class, 'getInlineRetries');

        return $method->invoke($this->createFactory(), $this->dsn($options));
    }

    private function getAmazonClientConfig(array $options): array
    {
        $factory = $this->createFactory();
        $dsn     = $this->dsn($options);

        $this->assertTrue(method_exists($factory, 'getAmazonClientConfig'));

        $method = new \ReflectionMethod(AmazonSesTransportFactory::class, 'getAmazonClientConfig');
        $method->setAccessible(true);

        return $method->invoke($factory, $dsn, 'access-key', 'secret-key', $options['region']);
    }
}
