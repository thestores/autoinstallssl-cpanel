<?php

declare(strict_types=1);

namespace SslPlugin\Store;

/**
 * Tells one server from another without revealing anything about it.
 *
 * The store remembers the ID of the server it was written on. After an account is moved or restored
 * elsewhere the IDs differ, and the plugin pauses instead of reissuing and installing from two places.
 */
final class ServerId
{
    public static function current(string $machineIdFile = '/etc/machine-id'): string
    {
        $source = '';
        if (is_readable($machineIdFile)) {
            $source = trim((string)@file_get_contents($machineIdFile));
        }
        if ($source === '') {
            // not visible inside some jailed shells: the host name still tells servers apart
            $source = 'host:' . strtolower((string)gethostname());
        }

        return self::hash($source);
    }

    /**
     * The ID from the host name alone: what current() gives where /etc/machine-id is not visible. The AutoInstall
     * SSL Agent writes the store with it, because its cron runs in jailshell; it is the same server.
     */
    public static function byHostName(): string
    {
        return self::hash('host:' . strtolower((string)gethostname()));
    }

    /**
     * The other IDs a store written on this server may carry (for AccountStore's $alsoThisServer).
     *
     * @return string[]
     */
    public static function alsoThisServer(): array
    {
        $host = self::byHostName();

        return $host === self::current() ? [] : [$host];
    }

    private static function hash(string $source): string
    {
        return substr(hash('sha256', 'sslplugin-server:' . $source), 0, 32);
    }
}
