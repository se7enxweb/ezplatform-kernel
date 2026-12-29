<?php

/**
 * Bootstrap for the unit tests inside a project that has this package installed.
 *
 * Composer reads "autoload-dev" of the project only, and bootstrap.php expects a vendor directory in the package.
 *
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
$package = dirname(__DIR__);
$loader = require getcwd() . '/vendor/autoload.php';

$composer = json_decode((string)file_get_contents($package . '/composer.json'), true);
foreach ($composer['autoload-dev']['psr-4'] as $namespace => $directory) {
    $loader->addPsr4($namespace, $package . '/' . $directory);
}

// settings of the tests, see bootstrap.php
if (!file_exists($package . '/config.php')) {
    copy($package . '/config.php-DEVELOPMENT', $package . '/config.php');
}
set_include_path($package . PATH_SEPARATOR . get_include_path());

class_alias('PHPUnit\Framework\TestCase', 'PHPUnit_Framework_TestCase');
Symfony\Bridge\PhpUnit\ClockMock::register(Symfony\Component\HttpFoundation\Request::class);
