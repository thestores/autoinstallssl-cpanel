<?php

declare(strict_types=1);

use SslPlugin\Update\Ed25519;
use SslPlugin\Update\Signature;
use SslPlugin\Update\TrustedKeys;

// CP-38: Ed25519 signatures of release files, checked through OpenSSL (cPanel's PHP has no sodium)
$keyPair = static function (): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
    $pem = openssl_pkey_get_details($key)['key'];

    return [$key, (string)Signature::rawKey($pem)];
};
$sign = static function ($key, string $message): string {
    openssl_sign($message, $sig, $key, 0);

    return base64_encode($sig);
};

return [
    'signature: a release signed with a trusted key passes, anything changed fails' => static function () use ($keyPair, $sign): void {
        if (PHP_VERSION_ID < 80400) {
            return; // Ed25519 in OpenSSL needs PHP 8.4 (cPanel's PHP); the DirectAdmin and Plesk plugins run older PHP and sign nothing
        }
        check(Signature::available(), 'cPanel PHP 8.4 can check Ed25519');
        [$key, $public] = $keyPair();
        same(44, strlen($public), 'raw key as base64');
        $message = '{"product":"sslplugin","version":"1.2.3","sha256":"' . hash('sha256', 'package') . '"}';
        $sig     = $sign($key, $message);
        check(Signature::verify($message, $sig, [$public]), 'signed by the trusted key');
        check(!Signature::verify($message . ' ', $sig, [$public]), 'one byte more');
        check(!Signature::verify(str_replace('1.2.3', '1.2.4', $message), $sig, [$public]), 'another version');
        [, $other] = $keyPair();
        check(!Signature::verify($message, $sig, [$other]), 'signed by a key that is not trusted');
        check(Signature::verify($message, $sig, [$other, $public]), 'one of several trusted keys (key replacement)');
        check(!Signature::verify($message, $sig, []), 'no trusted key: nothing passes');
    },
    'signature: broken signatures and keys are refused, never an error' => static function () use ($keyPair, $sign): void {
        if (PHP_VERSION_ID < 80400) {
            if (function_exists('sodium_crypto_sign_keypair')) {
                // checked through sodium: broken signatures and keys are refused just the same
                $pair   = sodium_crypto_sign_keypair();
                $public = base64_encode(sodium_crypto_sign_publickey($pair));
                $sig    = base64_encode(sodium_crypto_sign_detached('x', sodium_crypto_sign_secretkey($pair)));
                check(Signature::verify('x', $sig, [$public]), 'a good signature passes');
                check(!Signature::verify('y', $sig, [$public]), 'another message');
                check(!Signature::verify('x', '', [$public]) && !Signature::verify('x', 'not base64!', [$public]), 'empty, not base64');
                check(!Signature::verify('x', base64_encode(substr((string)base64_decode($sig), 0, 63)), [$public]), 'short');
                check(!Signature::verify('x', $sig, ['', 'abc', base64_encode(str_repeat('a', 31))]), 'keys of the wrong size');

                return;
            }
            try {
                Signature::verify('x', 'eA==', [base64_encode(str_repeat('a', 32))]);
                check(false, 'without OpenSSL Ed25519 or sodium a signature cannot be checked, so nothing may pass');
            } catch (\SslPlugin\Update\SignatureUnavailableException $e) {
                check(str_contains($e->getMessage(), 'PHP 8.4'), 'the reason names the PHP version needed');
            }

            return;
        }
        [$key, $public] = $keyPair();
        $sig = $sign($key, 'x');
        check(!Signature::verify('x', '', [$public]), 'empty');
        check(!Signature::verify('x', 'not base64!', [$public]), 'not base64');
        check(!Signature::verify('x', base64_encode(substr((string)base64_decode($sig), 0, 63)), [$public]), 'short');
        check(!Signature::verify('x', $sig, ['', 'abc', base64_encode(str_repeat('a', 31)), $sig]), 'keys of the wrong size');
        same(null, Signature::pem(base64_encode(str_repeat('a', 33))));
        same(null, Signature::rawKey("-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE\n-----END PUBLIC KEY-----"), 'not an Ed25519 key');
        same($public, Signature::rawKey((string)Signature::pem($public)), 'PEM and raw forms agree');
    },
    'signature: two release keys are trusted, both real Ed25519 public keys, and neither signs a stranger\'s data' => static function () use ($keyPair, $sign): void {
        same(2, count(TrustedKeys::KEYS));
        same(2, count(array_unique(TrustedKeys::KEYS)));
        foreach (TrustedKeys::KEYS as $key) {
            check(Signature::pem($key) !== null, 'a 32-byte key: ' . $key);
        }
        if (PHP_VERSION_ID < 80400) {
            return;
        }
        [$key] = $keyPair();
        check(!Signature::verify('x', $sign($key, 'x'), TrustedKeys::KEYS), 'a signature of another key is refused');
    },
    'signature: plain PHP check (older cPanel PHP) passes the RFC 8032 vectors' => static function (): void {
        check(Ed25519::available(), 'cPanel PHP has bcmath');
        $vectors = [
            ['d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a', '', 'e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b'],
            ['3d4017c3e843895a92b70aa74d1b7ebc9c982ccf2ec4968cc0cd55f12af4660c', '72', '92a009a9f0d4cab8720e820b5f642540a2b27b5416503f8fb3762223ebdb69da085ac1e43e15996e458f3613d0f11d8c387b2eaeb4302aeeb00d291612bb0c00'],
            ['fc51cd8e6218a1a38da47ed00230f0580816ed13ba3303ac5deb911548908025', 'af82', '6291d657deec24024827e69c3abe01a30ce548a284743a445e3680d7db5ac3ac18ff9b538d16f290ae67f760984dc6594a7c15e9716ed28dc027beceea1ec40a'],
        ];
        foreach ($vectors as $i => [$key, $msg, $sig]) {
            [$key, $msg, $sig] = [hex2bin($key), (string)hex2bin($msg), hex2bin($sig)];
            check(Ed25519::verify($msg, $sig, $key), 'vector ' . ($i + 1));
            check(!Ed25519::verify($msg . 'x', $sig, $key), 'vector ' . ($i + 1) . ' with another message');
            $bad = $sig;
            $bad[40] = chr(ord($bad[40]) ^ 1);
            check(!Ed25519::verify($msg, $bad, $key), 'vector ' . ($i + 1) . ' with a changed S');
        }
    },
    'signature: plain PHP check agrees with OpenSSL and refuses malformed input' => static function () use ($keyPair, $sign): void {
        if (PHP_VERSION_ID < 80400) {
            return;
        }
        for ($i = 0; $i < 3; $i++) {
            [$key, $public] = $keyPair();
            $message = '{"product":"sslplugin","version":"1.' . $i . '.0","sha256":"' . hash('sha256', (string)$i) . '"}';
            $sig = base64_decode($sign($key, $message));
            check(Ed25519::verify($message, $sig, base64_decode($public)), 'OpenSSL signature ' . $i);
            check(!Ed25519::verify(strrev($message), $sig, base64_decode($public)), 'OpenSSL signature ' . $i . ', other message');
        }
        [$key, $public] = $keyPair();
        $sig = base64_decode($sign($key, 'm'));
        check(!Ed25519::verify('m', substr($sig, 0, 32) . str_repeat("\xff", 32), base64_decode($public)), 'S above the group order');
        check(!Ed25519::verify('m', $sig, str_repeat("\xff", 32)), 'key that is no point (y above p)');
        check(!Ed25519::verify('m', $sig, 'short'), 'short key');
        check(!Ed25519::verify('m', 'short', base64_decode($public)), 'short signature');
    },
];
