<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

use SslPlugin\I18n\Lang;

/**
 * Builds a certificate request for a key the panel already holds, with the domain name as its only field, or with
 * the organisation's name and place as well for OV / EV orders.
 *
 * Used for domain-validated certificates: cPanel's own generator, for one, insists on country, state, city and
 * organisation, which a customer protecting a website should not be asked for and which the certificate
 * authority ignores anyway. Organisation-validated orders need a request with real details instead.
 *
 * The extra names of an order are not put into the request: the Gateway takes them from the order itself.
 */
final class LocalCsr
{
    /**
     * @param string $keyPem the private key; used here and not kept
     * @param array<string,string> $subject more subject fields (countryName, stateOrProvinceName, localityName,
     *                                     organizationName) for organisation-validated orders; [] = the name only
     * @return string the request in PEM
     */
    public static function build(string $keyPem, string $commonName, array $subject = []): string
    {
        $commonName = Names::clean([$commonName])[0];
        if (strlen($commonName) > 64) {
            throw new \InvalidArgumentException(Lang::t('The main domain name is too long for a certificate (64 characters at most).'));
        }
        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new PanelException(Lang::t('The private key could not be read.'));
        }
        $dn = ['commonName' => $commonName];
        foreach (['countryName' => 2, 'stateOrProvinceName' => 128, 'localityName' => 128, 'organizationName' => 64] as $field => $max) {
            $value = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)($subject[$field] ?? '')));
            if ($value !== '') {
                $dn[$field] = mb_substr($value, 0, $max);
            }
        }
        $csr = @openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => __DIR__ . '/csr.cnf']);
        $pem = '';
        if ($csr === false || $csr === true || !openssl_csr_export($csr, $pem)) {
            throw new PanelException(Lang::t('The certificate request could not be created.'));
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's message queue so later calls do not report these
        }

        return trim($pem);
    }

    /**
     * A request that lists every name (ACME servers compare the request's names with the order's).
     *
     * @param string[] $names the first one becomes the common name too
     */
    public static function forNames(string $keyPem, array $names): string
    {
        $names = Names::clean($names);
        if ($names === [] || count($names) > 100) {
            throw new \InvalidArgumentException('A request needs 1 to 100 names.');
        }
        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new PanelException(Lang::t('The private key could not be read.'));
        }
        $config = tempnam(sys_get_temp_dir(), 'spcsr');
        if ($config === false) {
            throw new PanelException(Lang::t('The certificate request could not be created.'));
        }
        try {
            $san = implode(',', array_map(static fn (string $n): string => 'DNS:' . $n, $names));
            file_put_contents($config, "[ req ]\ndistinguished_name = plugin_dn\nstring_mask = utf8only\nreq_extensions = plugin_ext\n\n[ plugin_dn ]\n\n[ plugin_ext ]\nsubjectAltName = " . $san . "\n");
            $dn  = strlen($names[0]) <= 64 ? ['commonName' => $names[0]] : [];
            $csr = @openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'plugin_ext']);
            $pem = '';
            if ($csr === false || $csr === true || !openssl_csr_export($csr, $pem)) {
                throw new PanelException(Lang::t('The certificate request could not be created.'));
            }
        } finally {
            @unlink($config);
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's message queue so later calls do not report these
        }

        return trim($pem);
    }

    /** @return array<string,string> the subject fields of a request, for checks */
    public static function subject(string $csrPem): array
    {
        $subject = @openssl_csr_get_subject($csrPem, false);

        return is_array($subject) ? array_map('strval', $subject) : [];
    }

    /** True when the request was made for this private key. */
    public static function matchesKey(string $csrPem, string $keyPem): bool
    {
        $fromCsr = @openssl_csr_get_public_key($csrPem);
        $fromKey = @openssl_pkey_get_private($keyPem);
        if ($fromCsr === false || $fromKey === false) {
            return false;
        }
        $a = openssl_pkey_get_details($fromCsr);
        $b = openssl_pkey_get_details($fromKey);

        return is_array($a) && is_array($b) && isset($a['key'], $b['key']) && hash_equals($a['key'], $b['key']);
    }
}
