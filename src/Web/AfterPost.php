<?php

declare(strict_types=1);

namespace SslPlugin\Web;

/**
 * Post/Redirect/Get for the plugin's pages: the page a form produced is kept for a moment and the browser is sent
 * to it by GET. Reloading it or going back then never sends the form again (a second approval e-mail, a second
 * change of the validation method).
 *
 * The kept page is read once, only in the same panel session (its file name is derived from the session's secret
 * token), and is gone after TTL seconds. Kept pages live in a folder only the page's user can read.
 */
final class AfterPost
{
    public const PARAM = 'shown';
    public const TTL   = 600;
    private const DIR  = 'after-post';

    /** @param string $base the folder the kept pages go in (it must exist already; it is never created) */
    public function __construct(private readonly string $base, private readonly string $sessionToken)
    {
    }

    public static function fromEnvironment(string $base): self
    {
        return new self($base, (string)(getenv('cp_security_token') ?: ''));
    }

    /** Keeps the page; returns its ID for the address, or '' when it cannot be kept (the page is then shown directly). */
    public function keep(string $html): string
    {
        $dir = $this->folder(true);
        if ($dir === null) {
            return '';
        }
        $this->sweep($dir);
        $id   = bin2hex(random_bytes(8));
        $file = $dir . '/' . $this->name($id);
        $old  = umask(0077);
        try {
            $ok = @file_put_contents($file, $html, LOCK_EX) === strlen($html);
        } finally {
            umask($old);
        }
        if (!$ok) {
            @unlink($file);

            return '';
        }

        return $id;
    }

    /** The kept page, once; null when there is none (read already, too old, another session). */
    public function take(mixed $id): ?string
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/D', $id)) {
            return null;
        }
        $dir = $this->folder(false);
        if ($dir === null) {
            return null;
        }
        $file = $dir . '/' . $this->name($id);
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $fresh = time() - (int)@filemtime($file) < self::TTL;
        $html  = $fresh ? @file_get_contents($file) : false;
        @unlink($file);

        return is_string($html) ? $html : null;
    }

    /**
     * The address to send the browser to: the same page, without the form, with the kept page's ID.
     *
     * @param array<string,mixed> $query
     */
    public static function url(string $self, array $query, string $id): string
    {
        $query = array_filter($query, static fn (mixed $v): bool => is_scalar($v));
        unset($query[self::PARAM]);

        return $self . '?' . http_build_query($query + [self::PARAM => $id], '', '&', PHP_QUERY_RFC3986);
    }

    private function name(string $id): string
    {
        return hash_hmac('sha256', 'sslplugin-after-post|' . $id, $this->sessionToken) . '.html';
    }

    private function folder(bool $make): ?string
    {
        if ($this->sessionToken === '' || !is_dir($this->base) || is_link($this->base)) {
            return null;
        }
        $dir = rtrim($this->base, '/') . '/' . self::DIR;
        if (is_link($dir)) {
            return null;
        }
        if (!is_dir($dir) && (!$make || !@mkdir($dir, 0700))) {
            return null;
        }

        return $dir;
    }

    private function sweep(string $dir): void
    {
        foreach (glob($dir . '/*.html') ?: [] as $file) {
            if (time() - (int)@filemtime($file) >= self::TTL) {
                @unlink($file);
            }
        }
    }
}
