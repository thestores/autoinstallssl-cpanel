<?php

declare(strict_types=1);

namespace SslPlugin\Acme;

use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Version;

/**
 * A small ACME client (RFC 8555) for a subscription with External Account Binding: account key ES256 (P-256),
 * every request signed, reads as POST-as-GET. Only what certificates for websites need: account, order,
 * http-01 challenge, finalize, download.
 */
final class AcmeClient
{
    private const TIMEOUT = 40;

    /** @var array<string,mixed>|null */
    private ?array $directory = null;
    private string $nonce = '';
    private \OpenSSLAsymmetricKey $key;
    /** @var array{crv:string,kty:string,x:string,y:string} */
    private array $jwk;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly string $directoryUrl,
        string $accountKeyPem,
        private string $accountUrl = '',
    ) {
        $key = @openssl_pkey_get_private($accountKeyPem);
        $ec  = $key === false ? null : (openssl_pkey_get_details($key)['ec'] ?? null);
        if ($key === false || !is_array($ec) || ($ec['curve_name'] ?? '') !== 'prime256v1') {
            throw new AcmeException('The ACME account key could not be read.');
        }
        $this->key = $key;
        $this->jwk = ['crv' => 'P-256', 'kty' => 'EC', 'x' => self::b64(str_pad((string)$ec['x'], 32, "\0", STR_PAD_LEFT)), 'y' => self::b64(str_pad((string)$ec['y'], 32, "\0", STR_PAD_LEFT))];
    }

    /** A new account key (PEM): one per account and subscription. */
    public static function newAccountKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $pem = '';
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new AcmeException('No ACME account key could be made.');
        }

        return $pem;
    }

    public function accountUrl(): string
    {
        return $this->accountUrl;
    }

    /** @return array<string,mixed> */
    public function directory(): array
    {
        if ($this->directory === null) {
            $answer = $this->send('GET', $this->directoryUrl, null);
            $dir    = json_decode($answer->body, true);
            if ($answer->status !== 200 || !is_array($dir) || !self::isUrl($dir['newNonce'] ?? null) || !self::isUrl($dir['newAccount'] ?? null) || !self::isUrl($dir['newOrder'] ?? null)) {
                throw new AcmeException('This address is not an ACME server (no ACME directory found).');
            }
            $this->directory = $dir;
        }

        return $this->directory;
    }

    public function termsOfService(): string
    {
        $terms = $this->directory()['meta']['termsOfService'] ?? '';

        return self::isUrl($terms) ? (string)$terms : '';
    }

    /**
     * Creates the account (or finds it again: the same key gives the same account) bound to the subscription.
     *
     * @param string $hmacKey the EAB HMAC key, base64url
     * @return string the account's URL
     */
    public function register(string $eabKid, #[\SensitiveParameter] string $hmacKey): string
    {
        $url       = (string)$this->directory()['newAccount'];
        $protected = self::b64(self::json(['alg' => 'HS256', 'kid' => $eabKid, 'url' => $url]));
        $payload   = self::b64(self::json($this->jwk));
        $mac       = hash_hmac('sha256', $protected . '.' . $payload, self::unb64($hmacKey), true);
        $answer    = $this->post($url, ['termsOfServiceAgreed' => true, 'externalAccountBinding' => ['protected' => $protected, 'payload' => $payload, 'signature' => self::b64($mac)]], true);
        if (!in_array($answer->status, [200, 201], true) || !self::isUrl($answer->header('location'))) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }

        return $this->accountUrl = $answer->header('location');
    }

    /**
     * @param string[] $names
     * @return array{url:string,order:array<string,mixed>}
     */
    public function newOrder(array $names): array
    {
        $ids    = array_map(static fn (string $n): array => ['type' => 'dns', 'value' => $n], array_values($names));
        $answer = $this->post((string)$this->directory()['newOrder'], ['identifiers' => $ids]);
        $order  = json_decode($answer->body, true);
        if ($answer->status !== 201 || !is_array($order) || !self::isUrl($answer->header('location'))) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }

        return ['url' => $answer->header('location'), 'order' => $order];
    }

    /** POST-as-GET of an order, authorization or challenge. @return array<string,mixed> */
    public function read(string $url): array
    {
        $answer = $this->post($url, null);
        $object = json_decode($answer->body, true);
        if ($answer->status !== 200 || !is_array($object)) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }

        return $object;
    }

    /** The text the http-01 file must hold for a challenge token. */
    public function keyAuthorization(string $token): string
    {
        return $token . '.' . self::b64(hash('sha256', self::json($this->jwk), true));
    }

    /** Tells the server the challenge is ready: the body is an empty object (RFC 8555 7.5.1). */
    public function respond(string $challengeUrl): void
    {
        $answer = $this->post($challengeUrl, []);
        if ($answer->status !== 200) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }
    }

    /** @return array<string,mixed> the order after finalize */
    public function finalize(string $finalizeUrl, string $csrPem): array
    {
        $der    = base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $csrPem), true);
        $answer = $this->post($finalizeUrl, ['csr' => self::b64((string)$der)]);
        $order  = json_decode($answer->body, true);
        if ($answer->status !== 200 || !is_array($order)) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }

        return $order;
    }

    /** The issued certificate with its chain, PEM. */
    public function certificate(string $url): string
    {
        $answer = $this->post($url, null, false, 'application/pem-certificate-chain');
        if ($answer->status !== 200 || !str_contains($answer->body, '-----BEGIN CERTIFICATE-----')) {
            throw AcmeException::fromAnswer($answer->status, $answer->body);
        }

        return $answer->body;
    }

    /** @param array<string,mixed>|null $payload null = POST-as-GET (empty payload), [] = empty object */
    private function post(string $url, ?array $payload, bool $withKey = false, string $accept = 'application/json'): HttpResponse
    {
        for ($try = 0; ; $try++) {
            if ($this->nonce === '') {
                $this->nonce = $this->send('GET', (string)$this->directory()['newNonce'], null)->header('replay-nonce');
            }
            $head = ['alg' => 'ES256', 'nonce' => $this->nonce, 'url' => $url];
            if ($withKey || $this->accountUrl === '') {
                $head['jwk'] = $this->jwk;
            } else {
                $head['kid'] = $this->accountUrl;
            }
            $protected = self::b64(self::json($head));
            $body64    = $payload === null ? '' : self::b64($payload === [] ? '{}' : self::json($payload));
            $signature = '';
            if (!openssl_sign($protected . '.' . $body64, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
                throw new AcmeException('The ACME request could not be signed.');
            }
            $this->nonce = '';
            $answer      = $this->send('POST', $url, self::json(['protected' => $protected, 'payload' => $body64, 'signature' => self::b64(self::rawSignature($signature))]), $accept);
            $this->nonce = $answer->header('replay-nonce');
            if ($try === 0 && $answer->status === 400 && str_contains($answer->body, 'badNonce')) {
                continue; // the server forgot the nonce: once more with a fresh one
            }

            return $answer;
        }
    }

    private function send(string $method, string $url, ?string $body, string $accept = 'application/json'): HttpResponse
    {
        if (!self::isUrl($url)) {
            throw new AcmeException('The ACME server gave an address the plugin does not use.');
        }
        $headers = ['Accept: ' . $accept, 'User-Agent: autoinstallssl/' . Version::current()];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/jose+json';
        }
        try {
            return $this->http->send($method, $url, $headers, $body, self::TIMEOUT);
        } catch (TransportException $e) {
            throw new AcmeException('The ACME server could not be reached: ' . $e->getMessage());
        }
    }

    /** openssl gives an ECDSA signature as DER; JWS wants r and s, 32 bytes each. */
    private static function rawSignature(string $der): string
    {
        $pos = 2 + ((ord($der[1] ?? "\0") & 0x80) ? (ord($der[1]) & 0x7f) : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len  = ord($der[$pos + 1] ?? "\0");
            $int  = ltrim(substr($der, $pos + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }

        return $out;
    }

    private static function isUrl(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 2000 && preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[^\s]*)?$#', $url) === 1;
    }

    private static function json(array $data): string
    {
        return (string)json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): string
    {
        return (string)base64_decode(strtr($text, '-_', '+/'), false);
    }
}
