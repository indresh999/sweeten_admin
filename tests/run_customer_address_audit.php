<?php

// Run: php tests/run_customer_address_audit.php
// Does not bootstrap Laravel or load .env. The test uses only in-memory SQLite.
// Supports this checkout's nested app/app layout without changing Composer files.
$root = dirname(__DIR__);
require_once $root . '/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader();
foreach (require $root . '/vendor/composer/autoload_psr4.php' as $namespace => $paths) {
    $loader->setPsr4($namespace, $paths);
}
$appPath = is_dir($root . '/app/app/Http') ? '/app/app' : '/app';
$loader->setPsr4('App\\', [$root . $appPath]);
$classes = require $root . '/vendor/composer/autoload_classmap.php';
foreach ($classes as $class => $path) {
    if (str_starts_with($class, 'App\\')) unset($classes[$class]);
}
$loader->addClassMap($classes);
$loader->register();
foreach (require $root . '/vendor/composer/autoload_files.php' as $path) {
    if (is_file($path)) require_once $path;
}
exit((new PHPUnit\TextUI\Application())->run([
    'phpunit', '--no-configuration',
    $root . '/tests/Unit/CustomerAddressOwnershipTest.php',
    $root . '/tests/Unit/AdminFinancialRoutesTest.php',
]));
