<?php

declare(strict_types=1);

// The classes under test come from the installed zip (var/plugins), not from this checkout.
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;

$kimai = getenv('KIMAI_DIR');
if ($kimai === false) {
    throw new RuntimeException('KIMAI_DIR is required: a Kimai with this plugin installed (see dev/ci.sh)');
}

require $kimai . '/vendor/autoload.php';
(new Dotenv())->bootEnv($kimai . '/.env');
// kimai:reload does not know the cache of TestKernel, and it is stale after a change of the plugin.
(new Filesystem())->remove($kimai . '/var/cache/holiday_tests');

require __DIR__ . '/WorkContract.php';
require __DIR__ . '/CalculationTestCase.php';
require __DIR__ . '/TestKernel.php';
require __DIR__ . '/DatabaseTestCase.php';
require __DIR__ . '/ApiTestCase.php';
