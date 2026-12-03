<?php

namespace App\Services;

class CheckoutQuoteToken
{
    public static function sign(array $state): string
    {
        $key = config('app.key');
        if (!is_string($key) || $key === '') {
            throw new \RuntimeException('An application signing key is required for checkout quotes.');
        }
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
            if ($key === false || $key === '') {
                throw new \RuntimeException('The application signing key is invalid.');
            }
        }
        return 'v1.' . hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), $key);
    }
}
