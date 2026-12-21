<?php

declare(strict_types=1);

use SslPlugin\Acme\AcmeClient;
use SslPlugin\Acme\AcmeException;
use SslPlugin\Acme\AcmeIssuer;
use SslPlugin\Acme\AcmeSettings;
use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Order\CertBundle;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\Sites;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// CP-41 option A: the account owner's own ACME subscription, issued by the plugin's own ACME client

if (!class_exists('FakeAcmeServer')) {
    /** An ACME server (RFC 8555) in memory: checks every signature, the EAB binding, nonces and the CSR's names */
    final class FakeAcmeServer implements HttpTransport
    {
        public const BASE = 'https://acme.example-ca.test';
        public string $hmac  = 'c2VjcmV0LWhtYWMta2V5LWZvci10ZXN0cw';
        public string $kid   = 'kid-test-0001';
        public string $terms = 'https://example-ca.test/terms.pdf';
        /** names the subscription does not hold */
        public array $notDelegated = [];
        /** names whose http-01 proof fails */
        public array $proofFails = [];
        public int $orders = 0;
        /** the EAB account was withdrawn: every order is refused as "unauthorized", with no names */
        public bool $withdrawn = false;
        public int $asked = 0;
        public int $finalized = 0;
        public ?string $jwk = null;
        /** @var array<string,string> path => content of the proof files the client placed */
        public array $files = [];
        private array $nonces = [];
        private array $order = [];
        private array $authz = [];
        private \OpenSSLAsymmetricKey $caKey;
        private string $caPem = "";
        public int $notAfter = 0;

        public function __construct()
        {
            $this->caKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $ca          = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test ACME CA'], $this->caKey, ['digest_alg' => 'sha256', 'config' => dirname(__DIR__) . '/src/Panel/csr.cnf']), null, $this->caKey, 3650, ['digest_alg' => 'sha256', 'config' => dirname(__DIR__) . '/src/Panel/csr.cnf']);
            openssl_x509_export($ca, $this->caPem);
        }

        public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
        {
            $path = substr($url, strlen(self::BASE));
            if ($method === 'GET' && $path === '/dir') {
                return $this->json(200, ['newNonce' => self::BASE . '/nonce', 'newAccount' => self::BASE . '/acct', 'newOrder' => self::BASE . '/order', 'meta' => ['termsOfService' => $this->terms]]);
            }
            if ($method === 'GET' && $path === '/nonce') {
                return $this->json(204, null);
            }
            check($method === 'POST', 'every other request is a signed POST');
            check(in_array('Content-Type: application/jose+json', $headers, true), 'JOSE content type');
            $jws       = json_decode((string)$body, true);
            $protected = json_decode(self::unb64($jws['protected']), true);
            check(isset($this->nonces[$protected['nonce']]), 'a fresh nonce');
            unset($this->nonces[$protected['nonce']]);
            same($url, $protected['url'], 'url in the signed header');
            same('ES256', $protected['alg']);
            $jwk = $protected['jwk'] ?? json_decode((string)$this->jwk, true);
            if (isset($protected['kid'])) {
                same(self::BASE . '/acct/1', $protected['kid'], 'account URL as kid');
            }
            check(openssl_verify($jws['protected'] . '.' . $jws['payload'], self::der(self::unb64($jws['signature'])), self::publicPem($jwk), OPENSSL_ALGO_SHA256) === 1, 'ES256 signature checks out');
            $payload = $jws['payload'] === '' ? null : json_decode(self::unb64($jws['payload']), true);

            if ($path === '/acct') {
                $eab = $payload['externalAccountBinding'];
                $eh  = json_decode(self::unb64($eab['protected']), true);
                same(['alg' => 'HS256', 'kid' => $this->kid, 'url' => $url], $eh, 'EAB header');
                same(json_encode($protected['jwk'], JSON_UNESCAPED_SLASHES), self::unb64($eab['payload']), 'EAB binds the account key');
                same(AcmeClient::b64(hash_hmac('sha256', $eab['protected'] . '.' . $eab['payload'], self::unb64($this->hmac), true)), $eab['signature'], 'EAB HMAC');
                same(true, $payload['termsOfServiceAgreed']);
                $this->jwk = json_encode($protected['jwk']);

                return $this->json(201, ['status' => 'valid'], self::BASE . '/acct/1');
            }
            if ($path === '/order') {
                $names = array_column($payload['identifiers'], 'value');
                $this->asked++;
                if ($this->withdrawn) {
                    return $this->json(403, ['type' => 'urn:ietf:params:acme:error:unauthorized', 'detail' => 'Account is not authorized']);
                }
                $bad   = array_values(array_intersect($names, $this->notDelegated));
                if ($bad !== []) {
                    // Sectigo's way: no sub-problems, the names in brackets
                    return $this->json(403, ['type' => 'urn:ietf:params:acme:error:unauthorized', 'detail' => 'A requested identifier has not been delegated [' . implode(', ', $bad) . ']']);
                }
                $this->orders++;
                $this->order = ['status' => 'pending', 'names' => $names];
                $this->authz = [];
                foreach ($names as $n) {
                    $this->authz[$n] = ['status' => 'pending', 'token' => AcmeClient::b64(random_bytes(24))];
                }

                return $this->json(201, $this->orderBody(), self::BASE . '/order/' . $this->orders);
            }
            if (str_starts_with($path, '/order/')) {
                same(null, $payload, 'order read is POST-as-GET');
                if ($this->order['status'] === 'processing') {
                    $this->order['status'] = 'valid';
                    return $this->json(200, $this->orderBody() + ['status' => 'processing']);
                }

                return $this->json(200, $this->orderBody());
            }
            if (str_starts_with($path, '/authz/')) {
                $n = substr($path, 7);

                return $this->json(200, ['identifier' => ['type' => 'dns', 'value' => $n], 'status' => $this->authz[$n]['status'], 'challenges' => [
                    ['type' => 'dns-01', 'url' => self::BASE . '/chall-dns/' . $n, 'token' => 'x'],
                    ['type' => 'http-01', 'url' => self::BASE . '/chall/' . $n, 'token' => $this->authz[$n]['token']] + ($this->authz[$n]['status'] === 'invalid' ? ['error' => ['detail' => 'Fetching http://' . $n . ' gave 404']] : []),
                ]]);
            }
            if (str_starts_with($path, '/chall/')) {
                if ($jws['payload'] !== 'e30') {
                    return $this->json(400, ['type' => 'urn:ietf:params:acme:error:payloadNotFound', 'detail' => 'Non empty payload.']); // DigiCert's answer
                }
                $n     = substr($path, 7);
                $token = $this->authz[$n]['token'];
                $want  = $token . '.' . AcmeClient::b64(hash('sha256', json_encode(json_decode((string)$this->jwk, true), JSON_UNESCAPED_SLASHES), true));
                $have  = $this->files['/home/acc/' . preg_replace('/^www\./', '', $n) . '/.well-known/acme-challenge/' . $token] ?? null;
                $this->authz[$n]['status'] = !in_array($n, $this->proofFails, true) && $have === $want ? 'valid' : 'invalid';
                if (!array_filter($this->authz, static fn (array $a): bool => $a['status'] !== 'valid')) {
                    $this->order['status'] = 'ready';
                }

                return $this->json(200, ['status' => 'processing']);
            }
            if ($path === '/finalize') {
                same('ready', $this->order['status']);
                $csr  = '-----BEGIN CERTIFICATE REQUEST-----' . "\n" . chunk_split(base64_encode(self::unb64($payload['csr'])), 64, "\n") . '-----END CERTIFICATE REQUEST-----';
                $cert = openssl_csr_sign($csr, $this->caPem, $this->caKey, 90, ['digest_alg' => 'sha256', 'x509_extensions' => 'plugin_ext', 'config' => $this->config($this->order['names'])], random_int(1000, 999999));
                $leaf = '';
                openssl_x509_export($cert, $leaf);
                $parsed = openssl_x509_parse($leaf);
                $this->notAfter = (int)$parsed['validTo_time_t'];
                same($this->order['names'], array_map(static fn (string $s): string => substr(trim($s), 4), explode(',', $parsed['extensions']['subjectAltName'])), 'the request lists every name of the order');
                $this->order['status'] = 'processing'; // Sectigo answers "processing" first
                $this->order['pem']    = $leaf . $this->caPem;
                $this->finalized++;

                return $this->json(200, $this->orderBody());
            }
            if ($path === '/cert') {
                same('application/pem-certificate-chain', substr($headers[0], 8));

                return new HttpResponse(200, $this->order['pem'], ['replay-nonce' => $this->nonce()]);
            }

            return $this->json(404, ['type' => 'urn:ietf:params:acme:error:malformed', 'detail' => 'unknown ' . $path]);
        }

        private function orderBody(): array
        {
            return ['status' => $this->order['status'], 'identifiers' => array_map(static fn (string $n): array => ['type' => 'dns', 'value' => $n], $this->order['names']),
                'authorizations' => array_map(static fn (string $n): string => self::BASE . '/authz/' . $n, $this->order['names']),
                'finalize' => self::BASE . '/finalize'] + ($this->order['status'] === 'valid' ? ['certificate' => self::BASE . '/cert'] : []);
        }

        private function json(int $status, ?array $body, string $location = ''): HttpResponse
        {
            return new HttpResponse($status, $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES), ['replay-nonce' => $this->nonce()] + ($location !== '' ? ['location' => $location] : []));
        }

        private function nonce(): string
        {
            $n                = bin2hex(random_bytes(8));
            $this->nonces[$n] = true;

            return $n;
        }

        private function config(array $names): string
        {
            $file = tempnam(sys_get_temp_dir(), 'acmeca');
            file_put_contents($file, "[ req ]\ndistinguished_name = dn\n[ dn ]\n[ plugin_ext ]\nsubjectAltName = " . implode(',', array_map(static fn (string $n): string => 'DNS:' . $n, $names)) . "\n");

            return $file;
        }

        private static function unb64(string $s): string
        {
            return (string)base64_decode(strtr($s, '-_', '+/'));
        }

        private static function der(string $raw): string
        {
            $int = static function (string $b): string {
                $b = ltrim($b, "\0");
                if ($b === '' || ord($b[0]) & 0x80) {
                    $b = "\0" . $b;
                }

                return "\x02" . chr(strlen($b)) . $b;
            };
            $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));

            return "\x30" . chr(strlen($seq)) . $seq;
        }

        private static function publicPem(array $jwk): string
        {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . self::unb64($jwk['x']) . self::unb64($jwk['y']);

            return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
    }

    final class FakeAcmeDomains implements Domains
    {
        public function __construct(public array $rows)
        {
        }

        public function all(): array
        {
            return $this->rows;
        }

        public function names(): array
        {
            return array_column($this->rows, 'name');
        }

        public function owner(string $certificateName): ?array
        {
            $name = preg_replace('/^www\./', '', strtolower($certificateName));
            foreach ($this->rows as $row) {
                if ($row['name'] === $name) {
                    return $row['type'] === 'parked_domain' ? $this->rows[0] : $row;
                }
            }

            return null;
        }

        public function contactEmail(): string
        {
            return '';
        }
    }

    final class FakeAcmeSites implements Sites
    {
        public array $installed = [];
        /** the panel refuses every install */
        public bool $failInstall = false;
        /** the panel does not answer: nothing can be read */
        public bool $blind = false;

        public function current(string $domain): ?array
        {
            if ($this->blind) {
                return null;
            }

            return isset($this->installed[$domain]) ? ['fingerprint' => CertBundle::fingerprintOf($this->installed[$domain]['certificate'])] + $this->installed[$domain] : null;
        }

        public function fingerprint(string $domain): string
        {
            return $this->current($domain)['fingerprint'] ?? '';
        }

        public function install(string $domain, string $certificate, string $key, string $chain): void
        {
            if ($this->failInstall) {
                throw new \SslPlugin\Panel\PanelException('install refused');
            }
            check(openssl_x509_check_private_key($certificate, $key), 'the key fits the certificate');
            $this->installed[$domain] = ['certificate' => $certificate, 'key' => $key, 'chain' => $chain];
        }

        public function restore(string $domain, array $previous): bool
        {
            return true;
        }
    }

    final class FakeAcmeProofs implements ProofFiles
    {
        public function __construct(private FakeAcmeServer $server)
        {
        }

        public function place(string $websiteFolder, string $fileName, string $content): string
        {
            $path                       = $websiteFolder . '/.well-known/acme-challenge/' . $fileName;
            $this->server->files[$path] = $content;

            return $path;
        }

        public function remove(string $path): void
        {
            unset($this->server->files[$path]);
        }
    }
}

$setup = static function (array $rows = []): array {
    $dir = sys_get_temp_dir() . '/sslplugin-acmeown-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $server  = new FakeAcmeServer();
    $domains = new FakeAcmeDomains($rows ?: [
        ['name' => 'shop.test', 'type' => 'main_domain', 'root' => '/home/acc/shop.test'],
        ['name' => 'blog.test', 'type' => 'addon_domain', 'root' => '/home/acc/blog.test'],
    ]);
    $sites   = new FakeAcmeSites();
    $clock   = new ArrayObject(['now' => 1_800_000_000]);
    $issuer  = new AcmeIssuer($dir, $server, $domains, $sites, new FakeAcmeProofs($server), static function (int $s) use ($clock): void {
        $clock['now'] += $s;
    }, static fn (): int => $clock['now']);

    return [$dir, $server, $issuer, $sites, $clock];
};
$settings = static fn (FakeAcmeServer $s): AcmeSettings => new AcmeSettings(FakeAcmeServer::BASE . '/dir', $s->kid, $s->hmac);

return [
    'acme own: problems from the server name the refused names (sub-problems or brackets)' => static function (): void {
        $e = AcmeException::fromAnswer(403, '{"type":"urn:ietf:params:acme:error:unauthorized","detail":"A requested identifier has not been delegated [mail.a.test, www.a.test]"}');
        same(['mail.a.test', 'www.a.test'], $e->names);
        check($e->namesNotAllowed(), 'not on the subscription');
        $e = AcmeException::fromAnswer(400, '{"type":"urn:ietf:params:acme:error:rejectedIdentifier","detail":"x","subproblems":[{"identifier":{"type":"dns","value":"B.test"}}]}');
        same(['b.test'], $e->names);
        check(!AcmeException::fromAnswer(429, '{"type":"urn:ietf:params:acme:error:rateLimited","detail":"slow down"}')->namesNotAllowed(), 'a rate limit is not a refusal of names');
        check(!AcmeException::fromAnswer(403, '{"type":"urn:ietf:params:acme:error:unauthorized","detail":"External account binding is no longer valid"}')->namesNotAllowed(), 'unauthorized with no names is about the account, not the names');
        same('The ACME server answered HTTP 502.', AcmeException::fromAnswer(502, '<html>')->getMessage());
    },

    'acme own: terms first, then the account with EAB; files root-only, no HMAC key in the state' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer] = $setup();
        $r = $issuer->connect($settings($server), '');
        same(['terms' => $server->terms, 'registered' => false], $r, 'terms must be accepted first');
        check(!$issuer->connected(), 'nothing saved yet');
        $r = $issuer->connect($settings($server), $server->terms);
        same(true, $r['registered']);
        check($issuer->connected(), 'connected');
        same('600', substr(sprintf('%o', fileperms($dir . '/' . AcmeIssuer::STATE)), -3));
        same('600', substr(sprintf('%o', fileperms($dir . '/' . AcmeIssuer::SETTINGS)), -3));
        check(!str_contains((string)file_get_contents($dir . '/' . AcmeIssuer::STATE), $server->hmac), 'HMAC key only in the settings file');
        $wrong       = new FakeAcmeServer();
        $wrong->hmac = 'd3JvbmctaG1hYy1rZXktZm9yLXRlc3Rz';
        try {
            (new AcmeIssuer($dir . '-x', $server, new FakeAcmeDomains([]), new FakeAcmeSites(), new FakeAcmeProofs($server)))->connect(new AcmeSettings(FakeAcmeServer::BASE . '/dir', $server->kid, $wrong->hmac), $server->terms);
            check(false, 'a wrong HMAC key is refused');
        } catch (Throwable $e) {
            check(str_contains($e->getMessage(), 'EAB HMAC'), 'the fake CA refuses it');
        }
    },

    'acme own: issues per website, leaves out names not on the subscription, answers challenges with {}, waits on processing' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites] = $setup();
        $server->notDelegated = ['www.blog.test'];
        $issuer->connect($settings($server), $server->terms);
        $done = $issuer->run();
        same([['website' => 'shop.test', 'result' => 'issued'], ['website' => 'blog.test', 'result' => 'issued']], $done);
        same(['shop.test', 'blog.test'], array_keys($sites->installed));
        $shop = openssl_x509_parse($sites->installed['shop.test']['certificate']);
        same('DNS:shop.test, DNS:www.shop.test', $shop['extensions']['subjectAltName']);
        $blog = openssl_x509_parse($sites->installed['blog.test']['certificate']);
        same('DNS:blog.test', $blog['extensions']['subjectAltName'], 'www.blog.test left out');
        same([], $server->files, 'proof files removed');
        $rows = $issuer->websites();
        same(['www.blog.test' => 'refused'], $rows[1]['left_out']);
        same($server->notAfter, $rows[1]['not_after']);
        same([], $issuer->run(), 'nothing due on the next run');
        same(2, $server->finalized);
    },

    'acme own: an account the server no longer accepts is one refusal per website, not a hunt for names' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer] = $setup();
        $issuer->connect($settings($server), $server->terms);
        $server->withdrawn = true;
        $issuer->run();
        same(2, $server->asked, 'one order request per website, no trial orders name by name');
        same(0, $server->orders);
        foreach ($issuer->websites() as $row) {
            check(!in_array('refused', (array)($row['left_out'] ?? []), true), 'no name is marked as not on the subscription');
        }
    },
    'acme own: a refused name is asked again after an hour, without a new certificate while it is still refused' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites, $clock] = $setup([['name' => 'blog.test', 'type' => 'main_domain', 'root' => '/home/acc/blog.test']]);
        $server->notDelegated = ['www.blog.test'];
        $issuer->connect($settings($server), $server->terms);
        $issuer->run();
        $clock['now'] += AcmeIssuer::REFUSED_TTL + 60;
        same([['website' => 'blog.test', 'result' => 'kept']], $issuer->run(), 'asked, still refused, nothing new issued');
        same(1, $server->finalized);
        $server->notDelegated = [];
        $clock['now'] += AcmeIssuer::REFUSED_TTL + 60;
        same([['website' => 'blog.test', 'result' => 'issued']], $issuer->run(), 'added to the subscription: certificate with www');
        same('DNS:blog.test, DNS:www.blog.test', openssl_x509_parse($sites->installed['blog.test']['certificate'])['extensions']['subjectAltName']);
    },

    'acme own: a failed proof leaves the name out for a day; renewal 30 days before the end; taken and switched-off websites left alone' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites, $clock] = $setup();
        $server->proofFails = ['www.shop.test'];
        $issuer->connect($settings($server), $server->terms);
        $issuer->setOn('blog.test', false);
        same([['website' => 'shop.test', 'result' => 'issued']], $issuer->run(['other.test']));
        same('DNS:shop.test', openssl_x509_parse($sites->installed['shop.test']['certificate'])['extensions']['subjectAltName']);
        same(['www.shop.test' => 'failed'], $issuer->websites()[0]['left_out']);
        same([], $issuer->run(), 'not tried again at once');

        $clock['now'] = $server->notAfter - 29 * 86400;
        $server->proofFails = [];
        same([['website' => 'shop.test', 'result' => 'issued']], $issuer->run(), 'renewed, www back after a day');
        same(2, $server->finalized);

        $issuer->setOn('blog.test', true);
        check(!in_array('blog.test', array_column($issuer->run(['blog.test']), 'website'), true), 'a website with a certificate order of its own is left alone');
    },

    'acme own: a certificate whose install failed is installed again later, never ordered again' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites, $clock] = $setup([['name' => 'blog.test', 'type' => 'main_domain', 'root' => '/home/acc/blog.test']]);
        $issuer->connect($settings($server), $server->terms);
        $sites->failInstall = true;
        same('problem', $issuer->run()[0]['result']);
        same(1, $server->finalized);
        check(is_array($issuer->state()['sites']['blog.test']['pending'] ?? null), 'the certificate is kept');
        same('600', substr(sprintf('%o', fileperms($dir . '/' . AcmeIssuer::STATE)), -3), 'with its key, account-only');
        same([], $issuer->run(), 'not tried again at once');

        $clock['now'] += AcmeIssuer::RETRY + 60;
        same('problem', $issuer->run()[0]['result'], 'still refused');
        same(1, $server->finalized, 'no second certificate');

        $clock['now'] += AcmeIssuer::RETRY + 60;
        $sites->failInstall = false;
        same([['website' => 'blog.test', 'result' => 'issued']], $issuer->run());
        same(1, $server->finalized, 'the kept certificate was installed');
        check(isset($sites->installed['blog.test']), 'installed');
        same(null, $issuer->state()['sites']['blog.test']['pending'] ?? null, 'nothing kept any more');
        same($server->notAfter, $issuer->websites()[0]['not_after']);
        same([], $issuer->run(), 'nothing due');

        // a kept certificate close to its end is dropped and a new one ordered
        $sites->failInstall = true;
        $clock['now'] = $server->notAfter - 29 * 86400;
        $issuer->run();
        same(2, $server->finalized);
        $clock['now'] += 86400;
        $sites->failInstall = false;
        $issuer->run();
        same(3, $server->finalized, 'the kept one had under 30 days left');
    },

    'acme own: a website the panel cannot read for a moment keeps its certificate; one gone for an hour gets a new one' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites, $clock] = $setup([['name' => 'blog.test', 'type' => 'main_domain', 'root' => '/home/acc/blog.test']]);
        $issuer->connect($settings($server), $server->terms);
        $issuer->run();
        same(1, $server->finalized);

        $clock['now'] += AcmeIssuer::LOOK_EVERY + 60;
        $sites->blind = true;
        same([], $issuer->run(), 'nothing read: nothing ordered');
        $clock['now'] += 1800;
        same([], $issuer->run(), 'still within the hour');
        $sites->blind = false;
        $clock['now'] += 60;
        same([], $issuer->run(), 'seen again: still ours');
        same(0, (int)($issuer->state()['sites']['blog.test']['empty_since'] ?? 0), 'forgotten');
        same(1, $server->finalized);

        $clock['now'] += AcmeIssuer::LOOK_EVERY + 60;
        $sites->blind = true;
        $issuer->run();
        $clock['now'] += AcmeIssuer::EMPTY_FOR + 60;
        same([['website' => 'blog.test', 'result' => 'issued']], array_map(static fn (array $r): array => array_intersect_key($r, ['website' => 0, 'result' => 0]), $issuer->run()), 'gone for an hour: a new certificate');
        same(2, $server->finalized);
    },

    'acme own: the job runs the subscription for an account without certificate orders; WHM overview gets a row' => static function () use ($setup, $settings): void {
        [$dir, $server, $issuer, $sites] = $setup([['name' => 'shop.test', 'type' => 'main_domain', 'root' => '/home/acc/shop.test']]);
        $issuer->connect($settings($server), $server->terms);
        $store  = new AccountStore($dir, 'server-a');
        $client = new Client(new FakeTransport(new HttpResponse(200, '{}')), new Environment(Environment::SANDBOX));
        $uapi   = new FakeUapi([]);
        $keys   = new \SslPlugin\Cpanel\KeyService($uapi);
        $doms   = new FakeAcmeDomains([['name' => 'shop.test', 'type' => 'main_domain', 'root' => '/home/acc/shop.test']]);
        $job    = new \SslPlugin\Worker\AccountJob($store, $client, new \SslPlugin\Order\Enroller($client, $store, $keys),
            new \SslPlugin\Order\Prover($client, $store, $doms, new \SslPlugin\Cpanel\ProofFile($dir), new \SslPlugin\Cpanel\ProofDns($uapi)),
            new \SslPlugin\Order\Installer($client, $store, $keys, $doms, $sites), $keys, new \SslPlugin\Order\Reissuer($client, $store, $keys), null, $doms, $issuer);
        $report = $job->run();
        same(true, $report['ran'], 'runs with no certificate orders');
        check(isset($sites->installed['shop.test']), 'certificate installed by the run');
        same('shop.test', $report['certificates'][0]['name']);
        same('issued', $report['certificates'][0]['stage']);
        same(2, $report['certificates'][0]['names']);
        same([], \SslPlugin\Worker\Index::clean($report)[0]['sites'] === ['shop.test'] ? [] : ['row cleaned wrong']);

        $r        = Record::create();
        $r->token = 'tok';
        $r->stage = 'issued';
        $r->names = ['shop.test'];
        $store->update(static fn (StoreData $d) => $d->put($r));
        same(['shop.test'], \SslPlugin\Worker\AccountJob::takenWebsites($store->read(), $doms), 'a certificate order takes its website');
    },

    'acme own: cPanel page connects with the terms checkbox, never shows the HMAC key, switches websites' => static function () use ($setup): void {
        [$dir, $server] = $setup();
        $guard = new FormGuard('/cpsess1234567890', 'alice');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
        $uapi  = new FakeUapi(['DomainInfo::domains_data' => [['domain' => 'shop.test', 'type' => 'main_domain', 'documentroot' => $dir]]]);
        $app   = new CpanelApp(new AccountStore($dir, 'server-a'), new Client(new FakeTransport(new HttpResponse(200, '{}')), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $uapi, null, null, $server);
        check(str_contains($app->handle('GET', [], []), '?page=acme'), 'linked from the certificate list');
        $page = $app->handle('GET', ['page' => 'acme'], []);
        check(str_contains($page, 'name="hmac"') && str_contains($page, 'Connect a subscription'), 'form shown');
        $post = ['do' => 'connect', FormGuard::FIELD => $guard->token('acme'), 'directory' => FakeAcmeServer::BASE . '/dir', 'kid' => $server->kid, 'hmac' => $server->hmac];
        $page = $app->handle('POST', ['page' => 'acme'], $post);
        check(str_contains($page, 'name="accept"') && str_contains($page, $server->terms), 'terms asked');
        $page = $app->handle('POST', ['page' => 'acme'], $post + ['accept' => '1', 'terms' => $server->terms]);
        check(str_contains($page, 'ACME subscription connected'), 'connected');
        check(!str_contains($page, $server->hmac), 'HMAC key never shown');
        check(str_contains($page, 'shop.test') && str_contains($page, 'Requested in the next few minutes'), 'website listed');
        $page = $app->handle('POST', ['page' => 'acme'], ['do' => 'connect', FormGuard::FIELD => $guard->token('acme'), 'directory' => 'http://bad', 'kid' => 'a b', 'hmac' => '']);
        check(str_contains($page, 'starting with https://') && str_contains($page, 'EAB key ID contains'), 'field errors');
        $page = $app->handle('POST', ['page' => 'acme'], ['do' => 'site', FormGuard::FIELD => $guard->token('acme'), 'website' => 'shop.test', 'on' => '0']);
        check(str_contains($page, 'shop.test is left out of the subscription.'), 'switched off');
        $page = $app->handle('POST', ['page' => 'acme'], ['do' => 'remove', FormGuard::FIELD => $guard->token('acme')]);
        check(str_contains($page, 'ACME subscription removed') && !file_exists($dir . '/' . AcmeIssuer::SETTINGS), 'removed');
        check(str_contains($app->handle('POST', ['page' => 'acme'], ['do' => 'remove']), 'Nothing was changed'), 'form guard');
    },
];
