<?php

require __DIR__ . '/checkout-bootstrap.php';
exit((new PHPUnit\TextUI\Application)->run(array_merge([
    __FILE__, '--no-configuration', '--colors=never', '--do-not-cache-result', __DIR__ . '/Unit/CheckoutSafetyTest.php',
], array_slice($argv, 1))));
