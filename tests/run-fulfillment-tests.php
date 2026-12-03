<?php

require __DIR__ . '/checkout-bootstrap.php';
exit((new PHPUnit\TextUI\Application)->run(array_merge([
    __FILE__, '--no-configuration', '--do-not-cache-result', '--colors=never', __DIR__ . '/Unit/FulfillmentSafetyTest.php',
], array_slice($argv, 1))));
