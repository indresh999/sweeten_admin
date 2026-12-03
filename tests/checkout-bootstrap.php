<?php

// Isolated audit tests: accommodate the existing app/app relocation without changing Composer.
$root = dirname(__DIR__);
foreach (require $root . '/vendor/composer/autoload_files.php' as $id => $file) {
    if (str_starts_with($file, $root . '/app/')) {
        $GLOBALS['__composer_autoload_files'][$id] = true;
    }
}
require_once $root . '/vendor/autoload.php';
spl_autoload_register(function ($class) use ($root) {
    if (str_starts_with($class, 'App\\')) {
        $file = $root . '/app/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, true, true);
