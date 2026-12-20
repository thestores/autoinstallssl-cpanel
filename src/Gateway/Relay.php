<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

use SslPlugin\Version;

/**
 * Root side of every Gateway call for a TSS token (bin/relay.php, run by the admin binary for a cPanel
 * account, or directly when the caller already is root). TSS stopped accepting an order token alone
 * (2026-12-15), so the call goes out with the hosting provider's API credentials (Credentials) and the order ID.
 *
 * The token stays the customer's proof of ownership, as in the TSS cPanel plugin 3.8.0:
 *  - the order ID comes from the token itself (base64 of "TokenID#!TokenCode", the TokenID carries the order ID),
 *  - the order is read by ID with the credentials and its token must equal the one presented (constant-time
 *    compare); a confirmed pair is remembered for a while (hash only); the call itself then goes out with the
 *    token in the path (the only way to complete an order) and the credentials,
 *  - only the plugin's own calls on that one order are carried (method + sub-path list, and only the body fields
 *    the plugin sends: with the credentials attached the Gateway might accept more), the account cannot name
 *    another order or another endpoint,
 *  - wrong tokens are counted per account and refused after MAX_FAILURES an hour,
 *  - the reseller's cost (order.total_amount, tax) and the token are taken out of every answer,
 *  - an order answer gets the product's own rules from the reseller's product list (withProduct()),
 *  - a waiting OV / EV order answer gets the state of the organisation's check (withOrganization()).
 *
 * Answers look like the Gateway's own, so the account side handles them exactly as before. Two answers are the
 * relay's own: 503 {code: SETUP} when no credentials are saved or they are refused, and 401 {code: AUX-1} for a
 * token that does not belong to the order it names.
 */
final class Relay
{
    public const DIR = '/var/cpanel/autoinstallssl/relay';
    public const MAX_FAILURES = 30;
    public const VERIFY_TTL = 43200;
    public const MAX_BODY = 1048576;
    public const PRODUCTS_TTL = 86400;
    public const ORG_TTL = 600;
    /** order status words of an order no certificate was issued for yet */
    private const WAITING = ['pending', 'processing', 'incomplete', 'new', 'awaiting'];

    /** method => allowed sub-paths: exactly the calls Client makes */
    private const CALLS = [
        'GET'   => ['', '/files'],
        'PUT'   => [''],
        'POST'  => ['', '/validation/recheck', '/validation/resend'],
        'PATCH' => ['/validation/change'],
    ];
    private const HEADERS = '/^(Accept: application\/json|Content-Type: application\/json|Content-Length: 0|X-Trace-Id: [0-9a-f]{16,64})$/D';
    /**
     * "METHOD suffix" => top-level body fields the plugin sends; with the credentials attached the Gateway may accept
     * more than a token alone could (a paid change, other options), so nothing else is carried. Absent = no body.
     */
    private const BODIES = [
        'PUT '                     => ['csr', 'common_name', 'contacts', 'alternative_names'],
        'POST '                    => ['csr', 'common_name', 'existing_alternative_names', 'submitted_alternative_names'],
        'PATCH /validation/change' => ['domain'],
        'POST /validation/recheck' => [],
    ];
    /** fields allowed inside those: a name with its method, the two contacts and their details */
    private const INNER = ['name', 'validation_method', 'administrator', 'technical', 'first_name', 'last_name', 'email', 'phone', 'title',
        // the organisation of an OV / EV order
        'organization', 'address_line_1', 'address_line_2', 'city', 'region', 'country', 'postal_code'];

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly Environment $environment,
        private readonly Credentials $credentials,
        private readonly string $dir = self::DIR,
    ) {
    }

    /**
     * @param string $account the cPanel account cPanel reports for the caller; '' = root itself (not limited)
     * @return array{status:int,body:string}|array{status:0,error:string,sent:bool}
     */
    public function handle(string $account, string $payload): array
    {
        $request = json_decode($payload, true);
        if (!is_array($request)) {
            return self::own(400, 'VAX-0', 'The request could not be read.');
        }
        $method = strtoupper((string)($request['method'] ?? ''));
        $suffix = (string)($request['suffix'] ?? '');
        $body   = $request['body'] ?? null;
        if (!in_array($suffix, self::CALLS[$method] ?? [], true)) {
            return self::own(400, 'VAX-0', 'This request is not allowed.');
        }
        if ($body !== null && (!is_string($body) || strlen($body) > self::MAX_BODY || !is_array(json_decode($body, true)))) {
            return self::own(400, 'VAX-0', 'The request body could not be read.');
        }
        if (!self::bodyAllowed($method . ' ' . $suffix, $body === null ? null : json_decode($body, true))) {
            return self::own(400, 'VAX-0', 'This request is not allowed.');
        }
        try {
            $token = Token::parse((string)($request['token'] ?? ''));
        } catch (InvalidTokenException) {
            $this->countFailure($account);

            return self::own(401, 'AUX-1', 'Authentication failed');
        }
        if ($token->vendor() !== Token::VENDOR_TSS) {
            return self::own(400, 'VAX-0', 'This request is not allowed.');
        }
        if ($this->tooManyFailures($account)) {
            return self::own(429, 'AUX-2', 'Too many wrong tokens. Please try again later.');
        }
        $mode   = $this->environment->mode();
        $header = $this->credentials->header($mode);
        if ($header === null) {
            return self::own(503, 'SETUP', 'No API credentials are saved for this server.');
        }

        $timeout = max(5, min(Client::WRITE_TIMEOUT, (int)($request['timeout'] ?? Client::READ_TIMEOUT)));
        $headers = ['Authorization: ' . $header, 'User-Agent: cpanel-plugin/' . Version::current()];
        foreach ((array)($request['headers'] ?? []) as $line) {
            if (is_string($line) && preg_match(self::HEADERS, $line)) {
                $headers[] = $line;
            }
        }

        $verified = $this->orderOf($token, $mode, $header, $account);
        if (is_array($verified)) {
            return $verified;
        }

        try {
            // the call itself keeps the token in the path, as the reseller's own WHMCS module sends it: completing an
            // order is only possible by token (by ID: 400 "Unsupported action", sandbox 2026-12-15)
            $answer = $this->transport->send($method, $this->url($token, rawurlencode($token->value()), $suffix), $headers, $body, $timeout);
        } catch (TransportException $e) {
            return ['status' => 0, 'error' => $e->getMessage(), 'sent' => $e->sent];
        }
        if ($answer->status === 401) {
            // the order was confirmed a moment ago: a refusal now is about the credentials
            return self::own(503, 'SETUP', 'The saved API credentials were not accepted.');
        }

        $body = self::clean($answer->body);
        if ($method === 'GET' && $suffix === '' && $answer->status === 200) {
            $body = $this->withProduct($body, $token, $mode, $header);
            $body = $this->withOrganization($body, $token, $mode, $header);
        }

        return ['status' => $answer->status, 'body' => $body];
    }

    /**
     * Adds items[0].product to an order answer: what a token alone cannot read (G2) but the reseller's product list
     * has: validation (DV / OV / EV), whether the main name may or must be a wildcard, the proof methods, the most
     * names. No label, brand or price. The list is read with the credentials at most once a day; without it the
     * answer stays as it is.
     */
    private function withProduct(string $body, Token $token, string $mode, string $header): string
    {
        $data = json_decode($body, true);
        $id   = is_array($data) ? (string)($data['items'][0]['product_id'] ?? '') : '';
        if ($id === '' || !is_array($data['items'][0])) {
            return $body;
        }
        $product = $this->products($token, $mode, $header)[$id] ?? null;
        if (!is_array($product)) {
            return $body;
        }
        $data['items'][0]['product'] = $product;

        return (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Adds items[0].organization.validation = {type, status} to the answer of an OV / EV order that still waits: how
     * far the certificate authority is with checking the organisation. Read with the credentials by the organisation
     * ID the confirmed order itself names, so an account learns about no other organisation; nothing but the two
     * words is passed on. Where organisations are not kept (the read is refused) the answer stays as it is. One
     * read per organisation in ORG_TTL, a refusal included.
     */
    private function withOrganization(string $body, Token $token, string $mode, string $header): string
    {
        $data = json_decode($body, true);
        $item = is_array($data) && is_array($data['items'][0] ?? null) ? $data['items'][0] : [];
        $type = strtoupper((string)($item['product']['validation'] ?? ''));
        $id   = $item['organization']['id'] ?? null;
        if (!in_array($type, ['OV', 'EV'], true) || !is_int($id) || $id <= 0
            || !in_array(strtolower((string)($data['order']['status'] ?? '')), self::WAITING, true)) {
            return $body;
        }
        $file  = 'organizations-' . $mode . '.json';
        $known = $this->readJson($file)[(string)$id] ?? null;
        if (!is_array($known) || ($known['type'] ?? '') !== $type || time() - (int)($known['time'] ?? 0) >= self::ORG_TTL) {
            $status = '';
            try {
                $answer = $this->transport->send('GET', $this->environment->baseUrl($token) . '/organizations/' . $id, ['Accept: application/json', 'Authorization: ' . $header, 'User-Agent: cpanel-plugin/' . Version::current()], null, Client::READ_TIMEOUT);
                $rows   = $answer->status === 200 ? (json_decode($answer->body, true)['validations'] ?? null) : null;
                foreach (is_array($rows) ? $rows : [] as $row) {
                    if (is_array($row) && ($row['category'] ?? 'tls') === 'tls' && strtoupper((string)($row['type'] ?? '')) === $type
                        && is_string($row['status'] ?? null) && preg_match('/^[a-z][a-z _-]{0,30}$/D', strtolower($row['status']))) {
                        $status = strtolower($row['status']);
                        break;
                    }
                }
            } catch (TransportException) {
                $status = '';
            }
            $known = ['time' => time(), 'type' => $type, 'status' => $status];
            $this->updateJson($file, static function (array $old) use ($id, $known): array {
                // organisations nobody asked about for a day are forgotten
                $old = array_filter($old, static fn ($row): bool => is_array($row) && time() - (int)($row['time'] ?? 0) < 86400);
                $old[(string)$id] = $known;

                return $old;
            });
        }
        if ($known['status'] === '') {
            return $body;
        }
        $data['items'][0]['organization']['validation'] = ['type' => $type, 'status' => $known['status']];

        return (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,array<string,mixed>> product ID => the fields withProduct() passes on */
    private function products(Token $token, string $mode, string $header): array
    {
        $cache = $this->readJson('products-' . $mode . '.json');
        if (is_array($cache['list'] ?? null) && time() - (int)($cache['time'] ?? 0) < self::PRODUCTS_TTL) {
            return $cache['list'];
        }
        try {
            $answer = $this->transport->send('GET', $this->environment->baseUrl($token) . '/products', ['Accept: application/json', 'Authorization: ' . $header, 'User-Agent: cpanel-plugin/' . Version::current()], null, Client::READ_TIMEOUT);
            $rows   = $answer->status === 200 ? json_decode($answer->body, true) : null;
        } catch (TransportException) {
            $rows = null;
        }
        if (!is_array($rows)) {
            // keep what was known; try again in an hour, not on every call
            $this->updateJson('products-' . $mode . '.json', static fn (array $old): array => ['time' => time() - self::PRODUCTS_TTL + 3600, 'list' => is_array($old['list'] ?? null) ? $old['list'] : []]);

            return is_array($cache['list'] ?? null) ? $cache['list'] : [];
        }
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || ($row['category'] ?? 'tls') !== 'tls') {
                continue;
            }
            $flag = static fn (mixed $v): ?bool => is_bool($v) ? $v : null;
            $list[$row['id']] = [
                'validation'  => strtoupper((string)($row['validation'] ?? '')),
                'dcv'         => array_values(array_filter((array)($row['dcv'] ?? []), 'is_string')),
                'common_name' => ['wildcard_allowed' => $flag($row['common_name']['wildcard_allowed'] ?? null), 'single_allowed' => $flag($row['common_name']['single_allowed'] ?? null)],
                'san'         => ['max' => is_int($row['san']['max'] ?? null) ? $row['san']['max'] : null, 'wildcard_allowed' => $flag($row['san']['wildcard_allowed'] ?? null)],
            ];
        }
        $this->updateJson('products-' . $mode . '.json', static fn (): array => ['time' => time(), 'list' => $list]);

        return $list;
    }

    /** The relay's answer as the account side reads it (UapiBroker, RelayBroker) */
    public static function decodeAnswer(string $answer, bool $write): HttpResponse
    {
        $data = json_decode($answer, true);
        if (!is_array($data) || !is_int($data['status'] ?? null)) {
            throw new TransportException('relay: unreadable answer', $write);
        }
        if ($data['status'] === 0) {
            throw new TransportException('relay: ' . (string)($data['error'] ?? 'no answer'), (bool)($data['sent'] ?? $write));
        }

        return new HttpResponse($data['status'], (string)($data['body'] ?? ''));
    }

    /**
     * The order ID the token is confirmed for, or the answer to give instead.
     *
     * @return string|array{status:int,body:string}|array{status:0,error:string,sent:bool}
     */
    private function orderOf(Token $token, string $mode, string $header, string $account): string|array
    {
        $ids = self::orderIds($token);
        if ($ids === []) {
            $this->countFailure($account);

            return self::own(401, 'AUX-1', 'Authentication failed');
        }
        $known = $this->readJson('verified.json');
        foreach ($ids as $id) {
            $row = $known[$mode . ':' . $id] ?? null;
            if (is_array($row) && hash_equals((string)($row['hash'] ?? ''), self::hash($mode, $id, $token)) && time() - (int)($row['time'] ?? 0) < self::VERIFY_TTL) {
                return $id;
            }
        }
        foreach ($ids as $id) {
            try {
                $answer = $this->transport->send('GET', $this->url($token, $id, ''), ['Accept: application/json', 'Authorization: ' . $header, 'User-Agent: cpanel-plugin/' . Version::current()], null, Client::READ_TIMEOUT);
            } catch (TransportException $e) {
                return ['status' => 0, 'error' => $e->getMessage(), 'sent' => false];
            }
            if ($answer->status === 401) {
                return self::own(503, 'SETUP', 'The saved API credentials were not accepted.');
            }
            if ($answer->status >= 500 || $answer->status === 429) {
                return ['status' => $answer->status, 'body' => self::clean($answer->body)];
            }
            if ($answer->status !== 200) {
                continue;
            }
            $order = json_decode($answer->body, true);
            $item  = is_array($order) && is_array($order['items'][0] ?? null) ? $order['items'][0] : [];
            if ((string)($item['id'] ?? '') === $id && hash_equals(self::normal((string)($item['token'] ?? '')), self::normal($token->value()))) {
                $this->updateJson('verified.json', function (array $data) use ($mode, $id, $token): array {
                    $data[$mode . ':' . $id] = ['hash' => self::hash($mode, $id, $token), 'time' => time()];
                    foreach ($data as $key => $row) {
                        if (!is_array($row) || time() - (int)($row['time'] ?? 0) > 90 * 86400) {
                            unset($data[$key]);
                        }
                    }

                    return $data;
                });

                return $id;
            }
        }
        $this->countFailure($account);

        return self::own(401, 'AUX-1', 'Authentication failed');
    }

    /**
     * Order IDs a TSS token can stand for. The token is the base64 of "TokenID#!TokenCode"; the TokenID is
     * 10 hex characters, the order ID in base64 without padding and on some tokens one more digit. Every candidate
     * is confirmed with the order itself before it is used.
     *
     * @return string[]
     */
    public static function orderIds(Token $token): array
    {
        $decoded = base64_decode(strtr($token->value(), '-_', '+/') . str_repeat('=', (4 - strlen($token->value()) % 4) % 4), true);
        $parts   = explode('#!', (string)$decoded, 2);
        if (count($parts) !== 2 || !preg_match('/^[0-9A-Fa-f]{10}([A-Za-z0-9+\/]{2,40})=*$/', $parts[0], $match)) {
            return [];
        }
        $candidates = [$match[1]];
        if (preg_match('/^(.+)[0-9]$/', $match[1], $shorter)) {
            $candidates[] = $shorter[1];
        }
        $ids = [];
        foreach ($candidates as $candidate) {
            if (strlen($candidate) % 4 === 1) {
                continue;
            }
            $id = base64_decode($candidate . str_repeat('=', (4 - strlen($candidate) % 4) % 4), true);
            if (is_string($id) && preg_match('/^[1-9][0-9]{0,14}$/', $id)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** Only the fields the plugin itself sends for this call; recheck = a plain list of names */
    private static function bodyAllowed(string $call, ?array $data): bool
    {
        if (!array_key_exists($call, self::BODIES)) {
            return $data === null;
        }
        if ($data === null) {
            return false;
        }
        if ($call === 'POST /validation/recheck') {
            return array_is_list($data) && $data !== [] && count($data) <= 250 && array_filter($data, static fn ($n): bool => !is_string($n)) === [];
        }
        if (array_is_list($data) || array_diff(array_keys($data), self::BODIES[$call]) !== []) {
            return false;
        }
        $inner = static function (mixed $value) use (&$inner): bool {
            if (!is_array($value)) {
                return $value === null || is_scalar($value);
            }
            if (!array_is_list($value) && array_diff(array_map('strval', array_keys($value)), self::INNER) !== []) {
                return false;
            }
            foreach ($value as $item) {
                if (!$inner($item)) {
                    return false;
                }
            }

            return true;
        };
        foreach ($data as $value) {
            if (!$inner($value)) {
                return false;
            }
        }

        return true;
    }

    /** Takes the reseller's cost and the token out of an answer; anything that is not JSON passes as it is */
    public static function clean(string $body): string
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return $body;
        }
        if (is_array($data['order'] ?? null)) {
            unset($data['order']['total_amount'], $data['order']['tax']);
        }
        foreach (is_array($data['items'] ?? null) ? array_keys($data['items']) : [] as $key) {
            if (is_array($data['items'][$key])) {
                unset($data['items'][$key]['token']);
            }
        }

        return (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param string $item the order ID, or the URL-encoded token */
    private function url(Token $token, string $item, string $suffix): string
    {
        return $this->environment->baseUrl($token) . '/certificates/tls/' . $item . $suffix;
    }

    /** @return array{status:int,body:string} an answer in the Gateway's own shape */
    private static function own(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => (string)json_encode(['code' => $code, 'message' => $message])];
    }

    private static function normal(string $token): string
    {
        return rtrim(strtr(trim($token), '-_', '+/'), '=');
    }

    private static function hash(string $mode, string $id, Token $token): string
    {
        return hash('sha256', $mode . '|' . $id . '|' . self::normal($token->value()));
    }

    private function tooManyFailures(string $account): bool
    {
        if ($account === '') {
            return false;
        }
        $row = $this->readJson('failures.json')[$account] ?? null;

        return is_array($row) && ($row['hour'] ?? '') === date('YmdH') && (int)($row['count'] ?? 0) >= self::MAX_FAILURES;
    }

    private function countFailure(string $account): void
    {
        if ($account === '') {
            return;
        }
        $hour = date('YmdH');
        $this->updateJson('failures.json', static function (array $data) use ($account, $hour): array {
            $row = is_array($data[$account] ?? null) ? $data[$account] : [];
            $data[$account] = ['hour' => $hour, 'count' => (($row['hour'] ?? '') === $hour ? (int)($row['count'] ?? 0) : 0) + 1];
            foreach ($data as $name => $entry) {
                if (!is_array($entry) || ($entry['hour'] ?? '') !== $hour) {
                    unset($data[$name]);
                }
            }

            return $data;
        });
    }

    /** @return array<string,mixed> */
    private function readJson(string $name): array
    {
        $data = is_readable($this->dir . '/' . $name) ? json_decode((string)@file_get_contents($this->dir . '/' . $name), true) : null;

        return is_array($data) ? $data : [];
    }

    /** Read-change-write under a lock, root-only files */
    private function updateJson(string $name, \Closure $change): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true)) {
            return;
        }
        $old    = umask(0077);
        $handle = @fopen($this->dir . '/' . $name, 'c+');
        umask($old);
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $data = json_decode((string)stream_get_contents($handle), true);
            $data = $change(is_array($data) ? $data : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string)json_encode($data, JSON_UNESCAPED_SLASHES));
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}
