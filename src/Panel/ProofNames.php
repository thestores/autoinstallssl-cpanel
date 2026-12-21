<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Where the certificate authority looks for a proof. Panel-independent.
 */
final class ProofNames
{
    public const FOLDER = '.well-known/pki-validation';

    public static function url(string $name, string $fileName): string
    {
        return 'http://' . $name . '/' . self::FOLDER . '/' . $fileName;
    }

    public static function safeName(string $fileName): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $fileName) && !str_contains($fileName, '..');
    }

    /** Most bytes of a validation file: the authorities' files hold a short code or hash */
    public const MAX_FILE = 4096;

    /**
     * Whether the plugin places this validation file on its own. Name and content come from the Gateway's answer, so
     * only what an authority really sends is written into a website folder: a plain .txt name and a short text. A
     * script name or a large body never is; the customer sees it and decides.
     */
    public static function fileAllowed(string $fileName, string $content): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,123}\.txt$/D', $fileName)
            && $content !== '' && strlen($content) <= self::MAX_FILE && !str_contains($content, "\0");
    }

    /**
     * Whether the plugin adds this DNS record on its own. Host and type come from the Gateway's answer, so only the
     * records authorities ask for are added: a CNAME or TXT on a host whose first label starts with "_", or a TXT on
     * the name being proven (a wildcard without "*.") or a domain above it (base-domain proof). Never a record that
     * could point a website elsewhere (a CNAME on www) or touch mail (SPF, DKIM, DMARC: TXT values "v=...").
     */
    public static function dnsAllowed(string $host, string $type, string $value, string $name): bool
    {
        $host = self::plain($host);
        $name = self::plain(str_starts_with($name, '*.') ? substr($name, 2) : $name);
        $type = strtoupper($type);
        if ($host === '' || $name === '' || !in_array($type, ['TXT', 'CNAME'], true)) {
            return false;
        }
        if ($type === 'TXT' && preg_match('/^\s*v=/i', $value)) {
            return false;
        }
        if (str_starts_with($host, '_')) {
            return true;
        }

        return $type === 'TXT' && str_contains($host, '.') && ($host === $name || str_ends_with($name, '.' . $host));
    }

    /** The full record name for a host the Gateway reported ("_abc", "_abc.example.com", "@" or ""). */
    public static function fullHost(string $host, string $name): string
    {
        $host = self::plain($host);
        $name = self::plain(str_starts_with($name, '*.') ? substr($name, 2) : $name);
        if ($host === '' || $host === '@') {
            return $name;
        }

        return $host === $name || str_ends_with($host, '.' . $name) ? $host : $host . '.' . $name;
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
