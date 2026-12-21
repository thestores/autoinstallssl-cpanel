<?php

declare(strict_types=1);

namespace SslPlugin\Migration;

/**
 * The order list the earlier version, AutoInstall SSL 3.x, keeps for one cPanel account: ~/.autoinstallssl/subscriptions.json
 * (folder 0700, file 0600, owned by the account; one row per order, keyed by the seller's order number).
 *
 * Read and written as the account only, under the same lock 3.x takes (an exclusive lock on the file itself), so a 3.x
 * page or task working at the same moment never loses a change. Nothing here ever creates the file.
 */
final class OldStore
{
    public const FOLDER = '.autoinstallssl';
    public const FILE   = 'subscriptions.json';
    /** a copy of the list as this plugin last wrote it: the list itself is rewritten in place, under 3.x's lock */
    public const COPY   = 'subscriptions.json.moving';

    public function __construct(private readonly string $home)
    {
    }

    public function path(): string
    {
        return rtrim($this->home, '/') . '/' . self::FOLDER . '/' . self::FILE;
    }

    /** 3.x's folder is there, with or without an order list (3.x made it on the first page visit) */
    public function hasFolder(): bool
    {
        $dir = rtrim($this->home, '/') . '/' . self::FOLDER;

        return is_dir($dir) || is_link($dir);
    }

    public function exists(): bool
    {
        return is_file($this->path()) && !is_link($this->path()) && !is_link(dirname($this->path()));
    }

    /** @return array<string,array<string,mixed>> order number => row */
    public function rows(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $fh = @fopen($this->path(), 'r');
        if ($fh === false) {
            return [];
        }
        flock($fh, LOCK_SH);
        $raw = stream_get_contents($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return self::decode((string)$raw) ?? $this->copy() ?? [];
    }

    /** False when the list is there but cannot be read as one (cut short by a crash, say): nothing may be concluded from it. */
    public function readable(): bool
    {
        if (!$this->exists()) {
            return true;
        }
        $raw = @file_get_contents($this->path());

        return is_string($raw) && self::decode($raw) !== null;
    }

    /** @return array<string,array<string,mixed>>|null */
    private function copy(): ?array
    {
        $file = dirname($this->path()) . '/' . self::COPY;
        if (!is_file($file) || is_link($file)) {
            return null;
        }

        return self::decode((string)@file_get_contents($file));
    }

    /**
     * Changes one row. $change gets the row and returns it changed (null: leave the file as it is).
     *
     * @param callable(array<string,mixed>):(?array<string,mixed>) $change
     */
    public function change(string $order, callable $change): bool
    {
        if (!$this->exists()) {
            return false;
        }
        $fh = @fopen($this->path(), 'r+');
        if ($fh === false) {
            return false;
        }
        flock($fh, LOCK_EX);
        $rows = self::decode((string)stream_get_contents($fh)) ?? $this->copy() ?? [];
        $ok   = false;
        if (is_array($rows[$order] ?? null)) {
            $row = $change($rows[$order]);
            if (is_array($row)) {
                $rows[$order] = $row;
                $json = json_encode($rows, JSON_PRETTY_PRINT);
                // the whole new list goes to a copy first (written aside, then renamed into place): a crash while
                // the list itself is rewritten leaves the copy to read from. The list keeps its own file, as 3.x
                // locks that file itself.
                $copy = dirname($this->path()) . '/' . self::COPY;
                $temp = $copy . '.' . bin2hex(random_bytes(4));
                if (is_string($json) && @file_put_contents($temp, $json) === strlen($json) && @chmod($temp, 0600) && @rename($temp, $copy)) {
                    ftruncate($fh, 0);
                    rewind($fh);
                    $ok = fwrite($fh, $json) === strlen($json);
                    fflush($fh);
                } else {
                    @unlink($temp);
                }
            }
        }
        flock($fh, LOCK_UN);
        fclose($fh);

        return $ok;
    }

    /**
     * Deletes the whole 3.x folder of this account (its order list, notes, log and page key), once every order is
     * moved or done with. Runs as the account; a link is removed as a link, never followed.
     */
    public function remove(): bool
    {
        $dir = rtrim($this->home, '/') . '/' . self::FOLDER;
        if (is_link($dir)) {
            return @unlink($dir);
        }
        if (!$this->readable()) {
            return false; // an order list that cannot be read is no proof that every order was moved
        }

        return !is_dir($dir) || self::wipe($dir);
    }

    private static function wipe(string $dir): bool
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                self::wipe($path);
            } else {
                @unlink($path);
            }
        }

        return @rmdir($dir);
    }

    /** @return array<string,array<string,mixed>>|null null: not an order list (empty or cut short) */
    private static function decode(string $raw): ?array
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $rows = [];
        foreach ($data as $key => $row) {
            if (is_array($row)) {
                $rows[(string)$key] = $row;
            }
        }

        return $rows;
    }
}
