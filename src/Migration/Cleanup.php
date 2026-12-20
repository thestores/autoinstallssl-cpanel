<?php

declare(strict_types=1);

namespace SslPlugin\Migration;

/**
 * When the files AutoInstall SSL 3.x left behind can go: each account's ~/.autoinstallssl, its settings set aside in
 * /var/cpanel/autoinstallssl/legacy-3x and the key of its saved credentials (/root/.autoinstallssl.key).
 *
 * Only after the daily automatic move, only once 3.x's API credentials are saved here, and not before SETTLE has
 * passed since the first automatic move. Then either every 3.x order is done with (moved, replaced by 3.x itself,
 * ended, its domain gone or its website using another certificate) in every account, or WAIT has passed since the
 * first automatic move: orders that never could move (no token, a refused move, a suspended account) do not keep
 * 3.x's files for ever.
 */
final class Cleanup
{
    public const SETTLE = 7 * 86400;  // never sooner: a moved order can still be compared with 3.x's own record
    public const WAIT   = 90 * 86400;
    public const FINAL  = [Mover::MOVED, Mover::REPLACED, Mover::GONE, Mover::ENDED, Mover::NOT_USED];

    /**
     * @param array<string,mixed> $state the move's result (migration.json): accounts => user => {error, skipped?, rows}
     * @param int $since when the first automatic move ran (0: not known yet)
     */
    public static function due(array $state, int $since, int $now, bool $credentialsTaken): bool
    {
        if (!$credentialsTaken || $since <= 0 || $now - $since < self::SETTLE) {
            return false;
        }
        if ($now - $since >= self::WAIT) {
            return true;
        }
        foreach ((array)($state['accounts'] ?? []) as $account) {
            if (!is_array($account) || (string)($account['error'] ?? '') !== '' || isset($account['skipped'])) {
                return false;
            }
            foreach ((array)($account['rows'] ?? []) as $row) {
                if (!in_array((string)($row['state'] ?? ''), self::FINAL, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
