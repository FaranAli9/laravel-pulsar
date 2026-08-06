#!/usr/bin/env php
<?php

declare(strict_types=1);

use Faran\Pulsar\Internal\Documentation\ManifestException;
use Faran\Pulsar\Internal\Documentation\ManifestTool;
use Faran\Pulsar\Internal\Documentation\Repository;

$autoload = dirname(__DIR__).DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

if (! is_file($autoload)) {
    fwrite(STDERR, "Development dependencies are required. Run composer install first.\n");
    exit(1);
}

require $autoload;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/documentation-manifest.php <generate|check>\n");
    exit(2);
}

try {
    $message = (new ManifestTool(new Repository(dirname(__DIR__))))->run($argv[1]);
    fwrite(STDOUT, $message.PHP_EOL);
    exit(0);
} catch (ManifestException $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Documentation manifest failed: '.$exception->getMessage().PHP_EOL);
    exit(1);
}
