<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Kernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kimai as installed, with the plugin's private services reachable for the tests (own cache folder).
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    private const PUBLIC_SERVICES = ['security.token_storage', 'security.authorization_checker', 'request_stack'];

    /** Symfony would take the folder of this file: this checkout, not Kimai. */
    public function getProjectDir(): string
    {
        return (string) getenv('KIMAI_DIR');
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/holiday_tests';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, 'KimaiPlugin\\HolidayBundle\\') && !$definition->isAbstract()) {
                $definition->setPublic(true);
            }
        }

        foreach (self::PUBLIC_SERVICES as $id) {
            $container->hasAlias($id) ? $container->getAlias($id)->setPublic(true) : $container->getDefinition($id)->setPublic(true);
        }
    }
}
