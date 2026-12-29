<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Config;

use MauticPlugin\AmazonSesBundle\Mailer\Factory\AmazonSesTransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class ServicesTest extends TestCase
{
    private const RATE_LIMIT_VARIABLE = 'MAUTIC_AMAZON_SES_RATE_LIMIT_DSN';

    protected function tearDown(): void
    {
        unset($_ENV[self::RATE_LIMIT_VARIABLE]);
    }

    /**
     * @dataProvider provideRateLimitSettings
     */
    #[DataProvider('provideRateLimitSettings')]
    public function testRateLimitDsnIsReadAsMauticReadsItsSettings(array $variables, ?string $expectedDsn): void
    {
        $_ENV = $variables + $_ENV;
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 3).'/Config')))->load('services.php');

        $argument = $container->getDefinition(AmazonSesTransportFactory::class)->getArgument('$rateLimitDsn');
        $dsn = $container->getParameterBag()->unescapeValue($container->resolveEnvPlaceholders($argument, true));

        $this->assertSame($expectedDsn, $dsn);
    }

    public static function provideRateLimitSettings(): array
    {
        return [
            'not set' => [[], null],
            'no special characters' => [[self::RATE_LIMIT_VARIABLE => 'redis://:secret@redis:6379'], 'redis://:secret@redis:6379'],
            'percent signs written twice' => [[self::RATE_LIMIT_VARIABLE => 'redis://:a%%40b%%2Fc@redis:6379'], 'redis://:a%40b%2Fc@redis:6379'],
        ];
    }
}
