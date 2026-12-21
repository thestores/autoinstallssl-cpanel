<?php

declare(strict_types=1);

namespace SslPlugin\Migration;

use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\Environment;

/**
 * Takes the reseller API credentials over from "AutoInstall SSL" 3.8.x, which keeps a Partner Code and
 * an API key per mode in /var/cpanel/autoinstallssl/settings.json (root, 0600), the key encrypted with AES-256-GCM
 * under a key file kept outside /var/cpanel (/root/.autoinstallssl.key). Root only.
 *
 * Only for a mode that has no pair here yet: a pair saved in this plugin is never replaced. A key is never shown
 * or logged.
 */
final class OldCredentials
{
    /** where this version's installer sets 3.x's own files aside when it takes its place */
    public const LEGACY   = '/var/cpanel/autoinstallssl/legacy-3x';
    public const SETTINGS = self::LEGACY . '/settings.json';
    public const KEYFILE  = '/root/.autoinstallssl.key';

    public function __construct(private readonly string $settings = self::SETTINGS, private readonly string $keyFile = self::KEYFILE)
    {
    }

    /** @return array<string,array{code:string,key:string}> environment => pair 3.x has (readable and well-formed only) */
    public function pairs(): array
    {
        if (!is_file($this->settings) || is_link($this->settings)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($this->settings), true);
        if (!is_array($data)) {
            return [];
        }
        $pairs = [];
        foreach (['live' => Environment::PRODUCTION, 'test' => Environment::SANDBOX] as $old => $mode) {
            $code = trim((string)($data[$old]['partner_code'] ?? ''));
            $key  = trim($this->reveal((string)($data[$old]['auth_token'] ?? '')));
            if ($code !== '' && Credentials::valid($code, $key)) {
                $pairs[$mode] = ['code' => $code, 'key' => $key];
            }
        }

        return $pairs;
    }

    /** The mode 3.x worked in (its setting LIVE / TEST), '' when it cannot be read */
    public function mode(): string
    {
        $data = is_file($this->settings) && !is_link($this->settings) ? json_decode((string)@file_get_contents($this->settings), true) : null;

        return match (is_array($data) ? strtoupper(trim((string)($data['mode'] ?? ''))) : '') {
            'TEST'  => Environment::SANDBOX,
            'LIVE'  => Environment::PRODUCTION,
            default => '',
        };
    }

    /** Every pair 3.x kept that can be read is saved here too: its settings and key file are no longer needed */
    public function allTaken(string $file = Credentials::FILE): bool
    {
        $now = Credentials::load($file);
        foreach (array_keys($this->pairs()) as $mode) {
            if ($now->pair($mode) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string> the environments a pair was taken over for
     */
    public function takeInto(string $file = Credentials::FILE): array
    {
        $now   = Credentials::load($file);
        $next  = $now;
        $taken = [];
        foreach ($this->pairs() as $mode => $pair) {
            if ($now->pair($mode) === null) {
                $next    = $next->with($mode, $pair);
                $taken[] = $mode;
            }
        }

        return $taken !== [] && $next->save($file) ? $taken : [];
    }

    /** 3.x's own reversal of its encryption; '' when the value cannot be read (key file missing or another one) */
    private function reveal(#[\SensitiveParameter] string $value): string
    {
        if (!str_starts_with($value, 'enc:v1:')) {
            return $value;
        }
        if (!function_exists('openssl_decrypt') || !is_file($this->keyFile) || is_link($this->keyFile)) {
            return '';
        }
        $key = base64_decode(trim((string)@file_get_contents($this->keyFile)), true);
        $raw = base64_decode(substr($value, 7), true);
        if (!is_string($key) || strlen($key) !== 32 || !is_string($raw) || strlen($raw) < 29) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? '' : $plain;
    }
}
