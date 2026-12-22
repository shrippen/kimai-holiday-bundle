<?php

declare(strict_types=1);

// The classes under test come from the installed zip (var/plugins), not from this checkout.
use Symfony\Component\Dotenv\Dotenv;

$kimai = getenv('KIMAI_DIR');
if ($kimai === false) {
    throw new RuntimeException('KIMAI_DIR is required: a Kimai with this plugin installed (see dev/ci.sh)');
}

require $kimai . '/vendor/autoload.php';
(new Dotenv())->bootEnv($kimai . '/.env');

require __DIR__ . '/CalculationFixture.php';
require __DIR__ . '/TestKernel.php';
require __DIR__ . '/DatabaseTestCase.php';
