<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Kernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kimai as installed, with the plugin's private classes and Kimai's …Service classes reachable for the
 * tests (own cache folder).
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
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
            if (preg_match('/^KimaiPlugin\\\\|^App\\\\.*Service$/', $id) === 1 && !$definition->isAbstract()) {
                $definition->setPublic(true);
            }
        }
    }
}
