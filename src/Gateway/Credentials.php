<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/**
 * The hosting provider's TSS reseller API credentials (Partner Code + API key), one pair per environment.
 * TSS no longer lets an order token call the API on its own (2026-12-15), so every call for a TSS
 * token is made by root with these credentials (see Relay). GGS tokens still work alone and need nothing here.
 *
 *   /var/cpanel/autoinstallssl/credentials.json   root:root 0600, written only by the WHM settings page
 *
 * The file never reaches a cPanel account: accounts only ever talk to the root relay. Never log a key.
 */
final class Credentials
{
    public const FILE = '/var/cpanel/autoinstallssl/credentials.json';

    private const CODE = '/^[A-Za-z0-9_-]{1,64}$/';
    private const KEY  = '/^[A-Za-z0-9+\/=_.-]{8,200}$/';

    /** @param array<string,array{code:string,key:string}> $pairs environment => pair */
    public function __construct(private readonly array $pairs = [])
    {
    }

    public static function load(string $file = self::FILE): self
    {
        $data  = is_readable($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $pairs = [];
        foreach ([Environment::PRODUCTION, Environment::SANDBOX] as $mode) {
            $pair = is_array($data) ? ($data['tss'][$mode] ?? null) : null;
            if (is_array($pair) && self::valid((string)($pair['code'] ?? ''), (string)($pair['key'] ?? ''))) {
                $pairs[$mode] = ['code' => (string)$pair['code'], 'key' => (string)$pair['key']];
            }
        }

        return new self($pairs);
    }

    public static function valid(string $code, string $key): bool
    {
        return (bool)preg_match(self::CODE, $code) && (bool)preg_match(self::KEY, $key);
    }

    /** @return array{code:string,key:string}|null */
    public function pair(string $mode): ?array
    {
        return $this->pairs[$mode] ?? null;
    }

    /** The Authorization header value for the Gateway, or null when no pair is saved for this environment */
    public function header(string $mode): ?string
    {
        $pair = $this->pair($mode);

        return $pair === null ? null : 'TSS ' . $pair['code'] . ':' . $pair['key'];
    }

    /** What the WHM page may show about a saved pair: the Partner Code and the last 4 characters of the key */
    public function hint(string $mode): string
    {
        $pair = $this->pair($mode);

        return $pair === null ? '' : $pair['code'] . ' / key ending ' . substr($pair['key'], -4);
    }

    /** @param array{code:string,key:string}|null $pair null removes the pair */
    public function with(string $mode, ?array $pair): self
    {
        $pairs = $this->pairs;
        if ($pair === null) {
            unset($pairs[$mode]);
        } else {
            $pairs[$mode] = $pair;
        }

        return new self($pairs);
    }

    /** Written root-only: new file first, then swapped in */
    public function save(string $file = self::FILE): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old  = umask(0077);
        try {
            $ok = @file_put_contents($temp, (string)json_encode(['tss' => $this->pairs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
        } finally {
            umask($old);
        }
        if (!$ok) {
            return false;
        }
        @chmod($temp, 0600);
        if (!@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    public function __debugInfo(): array
    {
        return ['modes' => array_keys($this->pairs)];
    }
}
