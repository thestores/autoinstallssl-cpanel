<?php

declare(strict_types=1);

namespace SslPlugin\Support;

/**
 * The account's own activity log: one JSON line per Gateway call and per noted problem, kept next to the account's
 * store (~/.sslplugin/activity.jsonl, 0600, owned by the account). Secrets are masked before anything gets here.
 * The background job hands the newest entries to the server's scheduler, which keeps a copy for the WHM log page;
 * root never reads this file itself.
 *
 * Writing to the log never breaks what is being logged.
 */
final class ActivityLog
{
    public const FILE      = 'activity.jsonl';
    public const MAX_BYTES = 262144;
    /** the same warning or error is written once in this time (seconds), however often it comes back */
    public const REPEAT_QUIET = 21600;
    private const REPEAT_TAIL = 65536;

    public const LEVELS = ['info', 'warning', 'error'];

    public function __construct(private readonly string $directory)
    {
    }

    /** Takes one entry of the Gateway client's logger (see Gateway\Client): method, masked path, status, trace ID. */
    public function gateway(array $entry): void
    {
        $status = (int)($entry['status'] ?? 0);
        $text   = '';
        if ($status === 0 || $status >= 400) {
            $answer = $entry['response'] ?? '';
            $text   = is_array($answer)
                ? (string)($answer['message'] ?? $answer['error'] ?? json_encode($answer, JSON_UNESCAPED_SLASHES))
                : (string)$answer;
        }
        $this->append([
            'kind'    => 'gateway',
            'level'   => $status === 0 || $status >= 500 ? 'error' : ($status >= 400 ? 'warning' : 'info'),
            'what'    => (string)($entry['method'] ?? '') . ' ' . (string)($entry['path'] ?? ''),
            'status'  => $status,
            'seconds' => (float)($entry['seconds'] ?? 0),
            'trace'   => (string)($entry['trace_id'] ?? ''),
            'text'    => $text,
        ]);
    }

    /** A problem or event worth seeing later, in words for the hosting provider. */
    public function note(string $level, string $text, string $trace = ''): void
    {
        $this->append([
            'kind'    => 'note',
            'level'   => in_array($level, self::LEVELS, true) ? $level : 'info',
            'what'    => $text,
            'status'  => 0,
            'seconds' => 0.0,
            'trace'   => $trace !== '' ? $trace : TraceId::current(),
            'text'    => '',
        ]);
    }

    /**
     * The newest entries, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function recent(int $max = 100, int $since = 0): array
    {
        $lines = [];
        foreach ([$this->path() . '.1', $this->path()] as $file) {
            if (is_file($file) && !is_link($file)) {
                $lines = array_merge($lines, file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
            }
        }
        $out = [];
        foreach (array_reverse($lines) as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || (int)($entry['t'] ?? 0) < $since) {
                continue;
            }
            $out[] = $entry;
            if (count($out) >= $max) {
                break;
            }
        }

        return array_reverse($out);
    }

    public function path(): string
    {
        return rtrim($this->directory, '/') . '/' . self::FILE;
    }

    /**
     * Is the same warning or error (same call, same answer) among the newest lines already, not older than
     * REPEAT_QUIET? Only the end of the file is read.
     *
     * @param array<string,mixed> $entry
     */
    private function saidLately(string $file, array $entry): bool
    {
        if (!is_file($file)) {
            return false;
        }
        $size = (int)filesize($file);
        $tail = (string)@file_get_contents($file, false, null, max(0, $size - self::REPEAT_TAIL));
        $from = time() - self::REPEAT_QUIET;
        foreach (array_reverse(explode("\n", $tail)) as $line) {
            $old = $line !== '' ? json_decode($line, true) : null;
            if (!is_array($old)) {
                continue;
            }
            if ((int)($old['t'] ?? 0) < $from) {
                return false;
            }
            if (($old['kind'] ?? '') === $entry['kind'] && ($old['what'] ?? '') === $entry['what'] && (int)($old['status'] ?? 0) === (int)$entry['status'] && ($old['text'] ?? '') === $entry['text']) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $entry */
    private function append(array $entry): void
    {
        try {
            $dir = rtrim($this->directory, '/');
            if ($dir === '' || is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
                return;
            }
            $file = $this->path();
            if (is_link($file)) {
                return;
            }
            $entry['what'] = mb_substr(Redactor::text((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $entry['what'])), 0, 200);
            $entry['text'] = mb_substr(Redactor::text((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $entry['text'])), 0, 300);
            if ($entry['level'] !== 'info' && $this->saidLately($file, $entry)) {
                return; // the same problem again (every background run meets it): once per REPEAT_QUIET is enough
            }
            $line          = json_encode(['id' => bin2hex(random_bytes(6)), 't' => time()] + $entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line === false) {
                return;
            }
            clearstatcache(true, $file);
            if (is_file($file) && (int)filesize($file) + strlen($line) > self::MAX_BYTES) {
                @rename($file, $file . '.1'); // one older file is kept, so the log never grows past twice the limit
            }
            $new = !is_file($file);
            @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
            if ($new) {
                @chmod($file, 0600);
            }
        } catch (\Throwable) {
            // the log must never break what it records
        }
    }
}
