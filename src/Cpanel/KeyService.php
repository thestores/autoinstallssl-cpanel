<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

use SslPlugin\I18n\Lang;

/**
 * Private keys and certificate requests, made and kept by cPanel itself (SSL/TLS > Private Keys).
 *
 * Every enrolment and every reissue gets a NEW key. The key text is only read when a certificate is
 * installed or exported; this class otherwise passes IDs around. Cleanup removes only keys the plugin
 * created and nothing still needs.
 */
final class KeyService implements \SslPlugin\Panel\Keys
{
    public const TYPES = \SslPlugin\Panel\KeyTypes::ALL;
    public const DEFAULT_TYPE = \SslPlugin\Panel\KeyTypes::DEFAULT;

    public function __construct(private readonly Uapi $uapi, private readonly string $label = 'SSL plugin')
    {
    }

    /**
     * @return array{id:string,type:string,created:int}
     */
    public function newKey(string $type = self::DEFAULT_TYPE, string $forName = ''): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported key type: ' . $type);
        }
        $data = $this->uapi->call('SSL', 'generate_key', [
            'keytype'       => $type,
            'friendly_name' => $this->friendlyName($forName),
        ]);
        $id = is_array($data) ? (string)($data['id'] ?? '') : '';
        if ($id === '') {
            throw new UapiException('SSL::generate_key', [], Lang::t('cPanel created no private key.'));
        }

        return ['id' => $id, 'type' => $type, 'created' => (int)($data['created'] ?? time())];
    }

    /**
     * @param string[] $names the first is the common name
     * @return array{id:string,text:string,names:string[]}
     */
    public function newCsr(string $keyId, array $names, CsrSubject $subject): array
    {
        $names = self::cleanNames($names);
        $data  = $this->uapi->call('SSL', 'generate_csr', [
            'key_id'        => $keyId,
            'domains'       => implode(',', $names),
            'friendly_name' => $this->friendlyName($names[0]),
        ] + $subject->toUapi());

        $id   = is_array($data) ? (string)($data['id'] ?? '') : '';
        $text = is_array($data) ? trim((string)($data['text'] ?? '')) : '';
        if ($id === '' || !str_contains($text, 'BEGIN CERTIFICATE REQUEST')) {
            throw new UapiException('SSL::generate_csr', [], Lang::t('cPanel created no certificate request.'));
        }

        return ['id' => $id, 'text' => $text, 'names' => $names];
    }

    /** The private key in PEM. Sensitive: use it, pass it on, never log or store it. */
    public function keyText(string $keyId): string
    {
        $data = $this->uapi->call('SSL', 'show_key', ['id' => $keyId]);
        $text = is_array($data) ? trim((string)($data['key'] ?? '')) : '';
        if (!str_contains($text, 'PRIVATE KEY')) {
            throw new UapiException('SSL::show_key', [], Lang::t('cPanel no longer has the private key of this certificate.'));
        }

        return $text;
    }

    public function keyExists(string $keyId): bool
    {
        foreach ($this->listKeys() as $key) {
            if ($key['id'] === $keyId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Looks through the private keys kept in cPanel for the one a certificate was issued for, whoever put it
     * there (uploaded by the customer, moved with the account, made by an earlier plugin). Null when cPanel has no
     * such key.
     *
     * cPanel's key list carries each key's public part, so EVERY key is compared with the certificates without
     * opening it; only a key whose public part fits is read and checked. A key whose public part cannot be
     * compared is still read one by one, at most $limit of them (meant for keys the list describes in a way not
     * seen here).
     *
     * @param string[] $certificates PEM; the first one that has a key wins
     * @return array{id:string,text:string}|null
     */
    public function findKeyFor(array $certificates, int $limit = 60): ?array
    {
        $wanted = [];
        foreach ($certificates as $certificate) {
            foreach (self::publicPartsOf((string)$certificate) as $part) {
                $wanted[$part] = true;
            }
        }
        $keys  = $this->listKeys();
        $fits  = [];
        $other = [];
        foreach ($keys as $key) {
            $part = self::normalPart($key['public']);
            if ($part === '' || $wanted === []) {
                $other[] = $key;
            } elseif (isset($wanted[$part])) {
                $fits[] = $key;
            }
        }
        $found = $this->firstFitting($fits, $certificates) ?? $this->firstFitting(array_slice($other, 0, $limit), $certificates);
        while (openssl_error_string() !== false) {
            // drain OpenSSL's message queue so later calls do not report these
        }

        return $found;
    }

    /**
     * @param array<int,array{id:string,public:string,name:string}> $keys
     * @param string[] $certificates
     * @return array{id:string,text:string}|null
     */
    private function firstFitting(array $keys, array $certificates): ?array
    {
        foreach ($keys as $key) {
            try {
                $text = $this->keyText($key['id']);
            } catch (UapiException $e) {
                continue;
            }
            foreach ($certificates as $certificate) {
                if (@openssl_x509_check_private_key($certificate, $text)) {
                    return ['id' => $key['id'], 'text' => $text];
                }
            }
        }

        return null;
    }

    /**
     * The public part of a certificate's key in the forms cPanel's key list may use: the RSA modulus, or the
     * ECDSA public point (with and without its leading 04).
     *
     * @return string[]
     */
    private static function publicPartsOf(string $certificate): array
    {
        $public = @openssl_pkey_get_public($certificate);
        $detail = $public === false ? false : openssl_pkey_get_details($public);
        if (!is_array($detail)) {
            return [];
        }
        if (isset($detail['rsa']['n'])) {
            return [self::normalPart(bin2hex($detail['rsa']['n']))];
        }
        if (isset($detail['ec']['x'], $detail['ec']['y'])) {
            $point = bin2hex($detail['ec']['x']) . bin2hex($detail['ec']['y']);

            return [self::normalPart('04' . $point), self::normalPart($point)];
        }

        return [];
    }

    /** Lower-case hex without separators or leading zeros, '' when it is not hex at all */
    private static function normalPart(string $part): string
    {
        $part = strtolower((string)preg_replace('/[\s:]/', '', $part));

        return preg_match('/^[0-9a-f]+$/', $part) === 1 ? ltrim($part, '0') : '';
    }

    /**
     * Removes the plugin's own keys and requests that nothing needs any more.
     *
     * A key is kept when a record still refers to it ($keep) or when ANY certificate stored in cPanel
     * was issued for it, whoever installed that certificate.
     *
     * @param string[] $ownKeyIds keys the plugin created
     * @param string[] $ownCsrIds requests the plugin created
     * @param string[] $keep      keys still referred to by a record
     * @param string[] $keepCsrs  requests still referred to by a record
     * @return array{keys:string[],csrs:string[]} what was removed
     */
    public function cleanup(array $ownKeyIds, array $ownCsrIds, array $keep, array $keepCsrs = []): array
    {
        $removed = ['keys' => [], 'csrs' => []];

        foreach (array_diff(array_unique($ownCsrIds), $keepCsrs) as $csrId) {
            if ($this->delete('delete_csr', (string)$csrId)) {
                $removed['csrs'][] = (string)$csrId;
            }
        }

        $candidates = array_diff(array_unique($ownKeyIds), $keep);
        if ($candidates === []) {
            return $removed;
        }
        $certificateKeys = $this->publicPartsOfCertificates();
        $existing        = [];
        foreach ($this->listKeys() as $key) {
            $existing[$key['id']] = $key['public'];
        }
        foreach ($candidates as $keyId) {
            $keyId = (string)$keyId;
            if (!isset($existing[$keyId])) {
                $removed['keys'][] = $keyId; // already gone: forget it
                continue;
            }
            if ($existing[$keyId] !== '' && isset($certificateKeys[$existing[$keyId]])) {
                continue;
            }
            if ($this->delete('delete_key', $keyId)) {
                $removed['keys'][] = $keyId;
            }
        }

        return $removed;
    }

    /** @return array<int,array{id:string,public:string,name:string}> */
    public function listKeys(): array
    {
        $keys = [];
        foreach ((array)$this->uapi->call('SSL', 'list_keys') as $row) {
            if (is_array($row) && isset($row['id'])) {
                $keys[] = ['id' => (string)$row['id'], 'public' => self::publicPart($row), 'name' => (string)($row['friendly_name'] ?? '')];
            }
        }

        return $keys;
    }

    /**
     * Lower-cased, checked list of names for a request: host names and wildcards only.
     *
     * @param string[] $names
     * @return string[]
     */
    public static function cleanNames(array $names): array
    {
        return \SslPlugin\Panel\Names::clean($names);
    }

    /** @return array<string,true> */
    private function publicPartsOfCertificates(): array
    {
        $parts = [];
        foreach ((array)$this->uapi->call('SSL', 'list_certs') as $row) {
            if (is_array($row) && ($part = self::publicPart($row)) !== '') {
                $parts[$part] = true;
            }
        }

        return $parts;
    }

    /** @param array<string,mixed> $row */
    private static function publicPart(array $row): string
    {
        $part = (string)($row['modulus'] ?? '');

        return $part !== '' ? $part : (string)($row['ecdsa_public'] ?? '');
    }

    private function delete(string $function, string $id): bool
    {
        try {
            $this->uapi->call('SSL', $function, ['id' => $id]);

            return true;
        } catch (UapiException $e) {
            return false;
        }
    }

    private function friendlyName(string $forName): string
    {
        return trim($this->label . ' ' . $forName . ' ' . gmdate('Y-m-d H:i'));
    }
}
