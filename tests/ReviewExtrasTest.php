<?php

declare(strict_types=1);

use SslPlugin\Support\Redactor;

return [
    'logs mask ACME and API secrets as well' => static function (): void {
        $data = Redactor::data(['hmac_key' => 'abcdefghijklmnopqrstuvwxyz', 'api_key' => 'abcdefghijklmnopqrstuvwxyz', 'eab' => ['hmac' => 'abcdefghijklmnopqrstuvwxyz'], 'name' => 'example.tld']);
        same(['hmac_key' => 'abcd…wxyz', 'api_key' => 'abcd…wxyz', 'eab' => ['hmac' => 'abcd…wxyz'], 'name' => 'example.tld'], $data);
    },
];
