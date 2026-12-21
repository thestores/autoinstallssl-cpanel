<?php

declare(strict_types=1);

namespace SslPlugin\Whm;

use SslPlugin\Config;
use SslPlugin\Cpanel\UapiCli;

/**
 * Whether this server's uapi command reads its arguments from standard input, for the WHM overview and the
 * diagnostics. Where it does not, background tasks refuse every step that would put a private key or an order
 * token on a command line, so the administrator has to know.
 *
 * The answer is kept per cPanel version ("it reads" for good, "it does not" for an hour, so one failed check
 * does not leave a wrong warning behind).
 */
final class UapiInput
{
    public const RETRY = 3600;

    /** @return bool|null null when it cannot be checked here (not root, no account on the server yet) */
    public static function reads(string $versionFile, ?string $cacheFile = null, string $usersDir = '/var/cpanel/users', ?int $now = null): ?bool
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }
        $now       = $now ?? time();
        $cacheFile = $cacheFile ?? dirname(Config::FILE) . '/uapi-input.json';
        $version   = trim((string)@file_get_contents($versionFile));
        $kept      = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : null;
        if (is_array($kept) && ($kept['version'] ?? null) === $version && is_bool($kept['reads'] ?? null)
            && ($kept['reads'] || $now - (int)($kept['at'] ?? 0) < self::RETRY)) {
            return $kept['reads'];
        }
        $account = '';
        foreach (@scandir($usersDir) ?: [] as $name) {
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name) && !in_array($name, ['system', 'nobody', 'root'], true) && is_file($usersDir . '/' . $name)) {
                $account = $name;
                break;
            }
        }
        $reads = $account !== '' ? UapiCli::serverReadsInput($account) : null;
        if ($reads !== null) {
            @file_put_contents($cacheFile, (string)json_encode(['version' => $version, 'reads' => $reads, 'at' => $now]), LOCK_EX);
            @chmod($cacheFile, 0600);
        }

        return $reads;
    }
}
