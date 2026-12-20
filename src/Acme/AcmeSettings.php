<?php

declare(strict_types=1);

namespace SslPlugin\Acme;

/**
 * The host's ACME subscription for the AutoSSL provider "AutoInstall SSL (ACME)" (CP-41): the ACME server address
 * and the EAB key ID + HMAC key the certificate service gave with the subscription.
 *
 *   /var/cpanel/autoinstallssl/acme.json   root:root 0600, written only by the WHM settings page,
 *                                         read by packaging/autossl/AutoInstallSsl.pm (the provider)
 *
 * The HMAC key is a secret: it is never shown again, never logged and never reaches a cPanel account.
 */
final class AcmeSettings
{
    public const FILE    = '/var/cpanel/autoinstallssl/acme.json';
    public const REFUSED = '/var/cpanel/autoinstallssl/acme-refused.json';
    public const ISSUED  = '/var/cpanel/autoinstallssl/acme-issued.json';
    public const PROVIDER = '/var/cpanel/perl/Cpanel/SSL/Auto/Provider/AutoInstallSsl.pm';
    public const MODULE   = 'AutoInstallSsl';

    private const KID  = '/^[A-Za-z0-9_-]{1,200}$/';
    private const HMAC = '/^[A-Za-z0-9_-]{16,400}$/';

    public function __construct(
        public readonly string $directory,
        public readonly string $kid,
        private readonly string $hmac,
    ) {
    }

    public static function load(string $file = self::FILE): ?self
    {
        $data = is_readable($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (!is_array($data)) {
            return null;
        }
        $directory = (string)($data['directory'] ?? '');
        $kid       = (string)($data['kid'] ?? '');
        $hmac      = (string)($data['hmac'] ?? '');

        return self::directoryError($directory) === null && self::kidError($kid) === null && self::hmacError($hmac) === null
            ? new self($directory, $kid, $hmac) : null;
    }

    /** The address as the host may paste it: an https URL, nothing after the path */
    public static function directoryError(string $url): ?string
    {
        if (strlen($url) > 300 || !preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%/-]*)?$#', $url)) {
            return 'Please enter the ACME server address as it came with the subscription, starting with https://.';
        }

        return null;
    }

    public static function kidError(string $kid): ?string
    {
        return preg_match(self::KID, $kid) ? null : 'The EAB key ID contains characters it never has. Please copy it again.';
    }

    public static function hmacError(string $hmac): ?string
    {
        return preg_match(self::HMAC, $hmac) ? null : 'The EAB HMAC key contains characters it never has. Please copy it again.';
    }

    /** The HMAC key in the base64url form the ACME client expects (some services hand it out as plain base64) */
    public static function normaliseHmac(string $hmac): string
    {
        return rtrim(strtr(trim($hmac), '+/', '-_'), '=');
    }

    /** For the ACME client only: never shown, logged or sent anywhere but in the signed account request */
    public function hmacKey(): string
    {
        return $this->hmac;
    }

    /** What the WHM page may show: the server and the end of the key ID, never the HMAC key */
    public function hint(): string
    {
        return $this->directory . ' / key ID ending ' . substr($this->kid, -4);
    }

    public function sameKeysAs(?self $other): bool
    {
        return $other !== null && $other->directory === $this->directory && $other->kid === $this->kid && hash_equals($other->hmac, $this->hmac);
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
            $body = ['directory' => $this->directory, 'kid' => $this->kid, 'hmac' => $this->hmac];
            $ok   = @file_put_contents($temp, (string)json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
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

    public static function remove(string $file = self::FILE): bool
    {
        return !is_file($file) || @unlink($file);
    }

    /** Names refused by the old subscription may be on the new one: forget them */
    public static function forgetRefused(string $file = self::REFUSED): void
    {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Is the provider chosen in WHM > Manage AutoSSL? */
    public static function active(string $autosslFile): bool
    {
        $data = is_file($autosslFile) ? json_decode((string)@file_get_contents($autosslFile), true) : null;

        return is_array($data) && ($data['provider'] ?? '') === self::MODULE;
    }

    public function __debugInfo(): array
    {
        return ['directory' => $this->directory];
    }
}
