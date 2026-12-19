<?php

declare(strict_types=1);

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Relay;
use SslPlugin\Gateway\RelayBroker;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\Snapshot;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;

// CP-40: TSS tokens go through the root relay with the hosting provider's API credentials

// a made-up TSS token in the real shape: base64 of "<10 hex><base64 order ID>#!<20 characters>" (40 bytes)
$tokenFor = static fn (string $orderId, string $code = 'AbCdEfGhIjKlMnOpQrSt'): string => rtrim(base64_encode('8539A4BC16' . rtrim(base64_encode($orderId), '=') . '#!' . $code), '=');
$tss      = $tokenFor('459497');
$other    = $tokenFor('459497', 'ZZZZZZZZZZZZZZZZZZZZ');
$ggs      = str_repeat('0123456789abcdef', 4);
$dir      = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-relay-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$creds    = new Credentials([Environment::PRODUCTION => ['code' => '12345678', 'key' => 'SecretKey123456']]);
$order    = static fn (string $token, string $id = '459497'): HttpResponse => new HttpResponse(200, (string)json_encode([
    'order' => ['id' => (int)$id, 'status' => 'pending', 'currency' => 'USD', 'total_amount' => 16.05, 'tax' => null],
    'items' => [['id' => (int)$id, 'product_id' => 'positivemdcssl', 'san' => ['single' => 2, 'wildcard' => 0], 'token' => $token]],
]));
$request  = static fn (string $token, string $method = 'GET', string $suffix = '', ?string $body = null): string => (string)json_encode(
    ['method' => $method, 'token' => $token, 'suffix' => $suffix, 'headers' => ['Accept: application/json', 'X-Trace-Id: ' . str_repeat('ab', 16), 'Authorization: TSS 1:evil'], 'body' => $body, 'timeout' => 30]
);

return [
    'relay: the order ID comes out of the token' => static function () use ($tss, $tokenFor): void {
        same(54, strlen($tss), 'real token length');
        same(Token::VENDOR_TSS, Token::parse($tss)->vendor());
        same('459497', Relay::orderIds(Token::parse($tss))[0]);
        same('458729', Relay::orderIds(Token::parse($tokenFor('458729')))[0]);
        same([], Relay::orderIds(Token::parse(rtrim(base64_encode(str_repeat('Ab3#', 10)), '='))), 'no TokenID shape');
    },
    'relay: token checked against the order, then the call goes out with the credentials' => static function () use ($tss, $creds, $order, $request, $dir): void {
        $d         = $dir();
        $transport = new FakeTransport([$order($tss), new HttpResponse(200, '{"order":{"id":459497,"status":"pending","total_amount":16.05,"tax":1},"items":[{"id":459497,"token":"x","domains":[]}]}')]);  // no product_id: no list read
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(200, $answer['status']);
        same(2, count($transport->sent), 'one look to confirm the token, then the call');
        same('https://my.gogetssl.com/whmcs/v2/certificates/tls/459497', $transport->sent[0]['url']);
        same('https://my.gogetssl.com/whmcs/v2/certificates/tls/' . rawurlencode($tss), $transport->sent[1]['url'], 'the call by token, as the reseller\'s WHMCS module sends it');
        $headers = implode("\n", $transport->sent[1]['headers']);
        check(str_contains($headers, 'Authorization: TSS 12345678:SecretKey123456'), 'the saved credentials');
        check(!str_contains($headers, 'evil'), 'an Authorization header from the account is dropped');
        check(str_contains($headers, 'X-Trace-Id: ' . str_repeat('ab', 16)), 'trace ID kept');
        check(!str_contains($answer['body'], 'total_amount') && !str_contains($answer['body'], '"tax"') && !str_contains($answer['body'], '"token"'), 'cost and token taken out');
        check(str_contains($answer['body'], '"status":"pending"'), 'the rest stays');
        same('600', substr(sprintf('%o', fileperms($d . '/verified.json')), -3), 'remembered root-only');
        check(!str_contains((string)file_get_contents($d . '/verified.json'), $tss), 'the token itself is not stored');

        // confirmed a moment ago: no second look
        $transport = new FakeTransport(new HttpResponse(200, '{"order":{"status":"active"}}'));
        (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss, 'GET', '/files'));
        same(1, count($transport->sent));
        same('https://my.gogetssl.com/whmcs/v2/certificates/tls/' . rawurlencode($tss) . '/files', $transport->sent[0]['url']);
    },
    'relay: a token that is not the order\'s own is refused and counted; too many and the account waits' => static function () use ($tss, $other, $creds, $order, $request, $dir): void {
        $d         = $dir();
        $transport = new FakeTransport($order($tss));
        $relay     = new Relay($transport, new Environment(), $creds, $d);
        $answer    = $relay->handle('mallory', $request($other, 'PUT', '', '{"csr":"x"}'));
        same(401, $answer['status']);
        check(str_contains($answer['body'], 'AUX-1'), 'looks like the Gateway\'s own token refusal');
        foreach ($transport->sent as $sent) {
            same('GET', $sent['method'], 'nothing but the look went out');
        }
        for ($i = 1; $i < Relay::MAX_FAILURES; $i++) {
            $relay->handle('mallory', $request($other));
        }
        same(429, $relay->handle('mallory', $request($tss))['status'], 'even the right token waits now');
        same(200, $relay->handle('alice', $request($tss))['status'], 'another account is not affected');
        same(200, $relay->handle('', $request($tss))['status'], 'root is never limited');
    },
    'relay: only the plugin\'s own calls, only TSS tokens, only readable bodies' => static function () use ($tss, $ggs, $creds, $request, $dir): void {
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $relay     = new Relay($transport, new Environment(), $creds, $dir());
        foreach ([['DELETE', ''], ['GET', '/cancel'], ['PUT', '/files'], ['GET', '/../products'], ['POST', '/validation/change']] as [$method, $suffix]) {
            same(400, $relay->handle('alice', $request($tss, $method, $suffix))['status'], $method . ' ' . $suffix);
        }
        same(400, $relay->handle('alice', $request($ggs))['status'], 'a GGS token never needs the credentials');
        same(400, $relay->handle('alice', $request($tss, 'PUT', '', 'not json'))['status']);
        same(400, $relay->handle('alice', 'garbage')['status']);
        same([], $transport->sent, 'nothing went out');
    },
    'relay: only the plugin\'s own body fields and headers are carried' => static function () use ($tss, $creds, $order, $request, $dir): void {
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $relay     = new Relay($transport, new Environment(), $creds, $dir());
        $bad = [
            ['PUT', '', '{"csr":"x","product_id":"other"}', 'another product'],
            ['PUT', '', '{"csr":"x","contacts":{"administrator":{"first_name":"A","price":"0"}}}', 'unknown inner field'],
            ['POST', '', '{"csr":"x","renewal":true}', 'renewal flag'],
            ['POST', '', '["a.tld"]', 'a list where an object belongs'],
            ['PATCH', '/validation/change', '{"domain":{"name":"a.tld","validation_method":"dns"},"san":{"single":5}}', 'buying names'],
            ['POST', '/validation/recheck', '{"names":["a.tld"]}', 'recheck takes a plain list'],
            ['POST', '/validation/resend', '{"x":1}', 'resend takes no body'],
            ['GET', '', '{"x":1}', 'a read takes no body'],
        ];
        foreach ($bad as [$method, $suffix, $body, $what]) {
            same(400, $relay->handle('alice', $request($tss, $method, $suffix, $body))['status'], $what);
        }
        same([], $transport->sent, 'nothing went out');

        $good = [
            ['PUT', '', '{"csr":"x","common_name":{"name":"a.tld","validation_method":"http"},"contacts":{"administrator":{"first_name":"A","last_name":"B","email":"a@a.tld","phone":"+3712","title":"Administrator"},"technical":{"first_name":"A"}},"alternative_names":[{"name":"www.a.tld","validation_method":"http"}]}'],
            ['POST', '', '{"csr":"x","common_name":{"name":"a.tld","validation_method":"dns"},"existing_alternative_names":[{"name":"www.a.tld"}],"submitted_alternative_names":[{"name":"www.a.tld","validation_method":"dns"}]}'],
            ['PUT', '', '{"csr":"x","common_name":{"name":"a.tld","validation_method":"dns"},"contacts":{"administrator":{"first_name":"A"},"technical":{"first_name":"A"},"organization":{"name":"A Ltd","address_line_1":"Street 1","address_line_2":"","city":"Riga","region":"Riga","country":"LV","postal_code":"LV-1010","phone":"+37120000000"}}}'],
            ['PATCH', '/validation/change', '{"domain":{"name":"a.tld","validation_method":"dns"}}'],
            ['POST', '/validation/recheck', '["a.tld","www.a.tld"]'],
        ];
        foreach ($good as [$method, $suffix, $body]) {
            $transport = new FakeTransport([$order($tss), new HttpResponse(200, '{}')]);
            same(200, (new Relay($transport, new Environment(), $creds, $dir()))->handle('alice', $request($tss, $method, $suffix, $body))['status'], $method . ' ' . $suffix);
        }

        $transport = new FakeTransport([$order($tss), new HttpResponse(200, '{}')]);
        $payload   = (string)json_encode(['method' => 'GET', 'token' => $tss, 'suffix' => '', 'headers' => ["Accept: application/json\n", "X-Trace-Id: abababababababab\nAuthorization: TSS 1:evil"], 'body' => null]);
        (new Relay($transport, new Environment(), $creds, $dir()))->handle('alice', $payload);
        check(!str_contains(implode('|', $transport->sent[1]['headers']), "\n"), 'no header with a line break');
    },
    'relay: an order answer gets the product\'s rules, from a list read once a day, without prices' => static function () use ($tss, $creds, $order, $request, $dir): void {
        $d        = $dir();
        $products = new HttpResponse(200, (string)json_encode([
            ['id' => 'positivemdcssl', 'label' => 'Brand X', 'category' => 'tls', 'validation' => 'DV', 'brand' => 'B', 'dcv' => ['email', 'http'], 'prices' => [['price' => 9.99]],
             'common_name' => ['wildcard_allowed' => false, 'single_allowed' => true], 'san' => ['max' => 997, 'wildcard_allowed' => false]],
            ['id' => 'cg_basic', 'category' => 'backup'],
        ]));
        $transport = new FakeTransport([$order($tss), $order($tss), $products]);
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        $item      = json_decode($answer['body'], true)['items'][0];
        same('DV', $item['product']['validation']);
        same(false, $item['product']['common_name']['wildcard_allowed']);
        same(997, $item['product']['san']['max']);
        check(!str_contains($answer['body'], '9.99') && !str_contains($answer['body'], 'Brand X'), 'no price, no label');
        same('https://my.gogetssl.com/whmcs/v2/products', $transport->sent[2]['url']);
        check(str_contains(implode('|', $transport->sent[2]['headers']), 'Authorization: TSS 12345678:'), 'list read with the credentials');

        $transport = new FakeTransport(new HttpResponse(200, (string)json_encode(['order' => ['status' => 'active'], 'items' => [['id' => 459497, 'product_id' => 'positivemdcssl']]])));
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(1, count($transport->sent), 'list and order confirmation remembered');
        same('DV', json_decode($answer['body'], true)['items'][0]['product']['validation']);

        $transport = new FakeTransport([$order($tss), $order($tss), new TransportException('down', false)]);
        $answer    = (new Relay($transport, new Environment(), $creds, $dir()))->handle('alice', $request($tss));
        same(200, $answer['status'], 'no list: the answer stays as it is');
        check(!isset(json_decode($answer['body'], true)['items'][0]['product']), 'no product block');
    },
    'relay: a waiting OV / EV order answer says how far the organisation\'s check is, and nothing else of it' => static function () use ($tss, $creds, $request, $dir): void {
        $d        = $dir();
        $order    = static fn (string $status = 'pending'): HttpResponse => new HttpResponse(200, (string)json_encode([
            'order' => ['id' => 459497, 'status' => $status],
            'items' => [['id' => 459497, 'product_id' => 'ov_one', 'organization' => ['id' => 303788], 'token' => $tss]],
        ]));
        $products = new HttpResponse(200, (string)json_encode([['id' => 'ov_one', 'category' => 'tls', 'validation' => 'OV'], ['id' => 'positivemdcssl', 'category' => 'tls', 'validation' => 'DV']]));
        $org      = static fn (string $status): HttpResponse => new HttpResponse(200, (string)json_encode(['status' => 'active', 'name' => 'Secret Name Ltd', 'phone' => '+100',
            'validations' => [['category' => 'cs', 'type' => 'OV', 'status' => 'active'], ['category' => 'tls', 'type' => 'EV', 'status' => 'active'], ['category' => 'tls', 'type' => 'OV', 'status' => $status]]]));

        $transport = new FakeTransport([$order(), $order(), $products, $org('pending')]);
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(['id' => 303788, 'validation' => ['type' => 'OV', 'status' => 'pending']], json_decode($answer['body'], true)['items'][0]['organization']);
        same('https://my.gogetssl.com/whmcs/v2/organizations/303788', $transport->sent[3]['url']);
        check(str_contains(implode('|', $transport->sent[3]['headers']), 'Authorization: TSS 12345678:'), 'read with the credentials');
        check(!str_contains($answer['body'], 'Secret Name') && !str_contains($answer['body'], '+100'), 'no details of the organisation');
        same(Snapshot::ORG_PENDING, Snapshot::fromGateway(json_decode($answer['body'], true))->orgCheck);

        // remembered for a while: no second read
        $transport = new FakeTransport([$order()]);
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(1, count($transport->sent));
        same('pending', json_decode($answer['body'], true)['items'][0]['organization']['validation']['status']);

        // read again once the time is over
        $file = $d . '/organizations-' . Environment::PRODUCTION . '.json';
        $old  = json_decode((string)file_get_contents($file), true);
        $old['303788']['time'] -= Relay::ORG_TTL + 1;
        file_put_contents($file, json_encode($old));
        $transport = new FakeTransport([$order(), $org('active')]);
        $answer    = (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(Snapshot::ORG_DONE, Snapshot::fromGateway(json_decode($answer['body'], true))->orgCheck);

        // an issued order: not asked at all
        $transport = new FakeTransport([$order('active')]);
        (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(1, count($transport->sent));

        // a refused read: the answer stays as it is, and the refusal is remembered too
        $d2        = $dir();
        $transport = new FakeTransport([$order(), $order(), $products, new HttpResponse(400, '{"code":"TSS-9002","message":"x"}'), $order()]);
        $relay     = new Relay($transport, new Environment(), $creds, $d2);
        $answer    = $relay->handle('alice', $request($tss));
        same(['id' => 303788], json_decode($answer['body'], true)['items'][0]['organization']);
        same('', Snapshot::fromGateway(json_decode($answer['body'], true))->orgCheck);
        $relay->handle('alice', $request($tss));
        same(5, count($transport->sent), 'no second try within the time');

        // a DV order never asks, whatever the answer names
        $dv = new HttpResponse(200, (string)json_encode(['order' => ['id' => 459497, 'status' => 'pending'], 'items' => [['id' => 459497, 'product_id' => 'positivemdcssl', 'organization' => ['id' => 5], 'token' => $tss]]]));
        $transport = new FakeTransport([$dv]);
        (new Relay($transport, new Environment(), $creds, $d))->handle('alice', $request($tss));
        same(1, count($transport->sent));
    },

    'relay: no credentials, or refused ones, give the setup answer, never a token error' => static function () use ($tss, $creds, $order, $request, $dir): void {
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $answer    = (new Relay($transport, new Environment(Environment::SANDBOX), $creds, $dir()))->handle('alice', $request($tss));
        same(503, $answer['status'], 'only a live pair is saved');
        check(str_contains($answer['body'], 'SETUP'), 'setup code');
        same([], $transport->sent);

        $answer = (new Relay(new FakeTransport(new HttpResponse(401, '{"code":"AUX-1"}')), new Environment(), $creds, $dir()))->handle('alice', $request($tss));
        same(503, $answer['status'], 'credentials refused on the look');
        $answer = (new Relay(new FakeTransport([$order($tss), new HttpResponse(401, '{"code":"AUX-1"}')]), new Environment(), $creds, $dir()))->handle('alice', $request($tss));
        same(503, $answer['status'], 'credentials refused on the call');
    },
    'relay: no answer is passed on with whether the request may have gone out' => static function () use ($tss, $creds, $order, $request, $dir): void {
        $answer = (new Relay(new FakeTransport([$order($tss), new TransportException('timeout', true)]), new Environment(), $creds, $dir()))->handle('alice', $request($tss, 'PUT', '', '{"csr":"x"}'));
        same(0, $answer['status']);
        $e = throws(TransportException::class, static fn () => Relay::decodeAnswer((string)json_encode($answer), true));
        check($e->sent, 'may have been carried out');
    },
    'client: TSS tokens go through the broker, GGS tokens straight out' => static function () use ($tss, $ggs, $creds, $order, $dir): void {
        $relayed = new FakeTransport([$order($tss), new HttpResponse(200, '{"order":{"status":"pending"},"items":[{"id":459497}]}')]);
        $direct  = new FakeTransport(new HttpResponse(200, '{"order":{"status":"active"}}'));
        $client  = new Client($direct, new Environment(), null, new RelayBroker(new Relay($relayed, new Environment(), $creds, $dir()), 'alice'));
        same('pending', $client->details(Token::parse($tss))['order']['status']);
        same('active', $client->details(Token::parse($ggs))['order']['status']);
        same(1, count($direct->sent), 'GGS only');
        check(str_ends_with($direct->sent[0]['url'], '/' . $ggs), 'GGS by token');
        same(2, count($relayed->sent), 'TSS through the relay');
    },
    'client: missing credentials read as a setup message, never as an order that may have gone out' => static function () use ($tss, $dir): void {
        $client = new Client(new FakeTransport(new HttpResponse(200, '{}')), new Environment(), null, new RelayBroker(new Relay(new FakeTransport(new HttpResponse(200, '{}')), new Environment(), new Credentials(), $dir()), 'alice'));
        $e      = throws(GatewayException::class, static fn () => $client->complete(Token::parse($tss), ['csr' => 'x']));
        same(GatewayException::KIND_UNAVAILABLE, $e->kind);
        check(str_contains($e->getMessage(), 'hosting provider'), $e->getMessage());
        check($e->isTemporary(), 'tried again automatically');
    },
    'credentials: saved root-only, read back, hint shows only the end of the key' => static function () use ($dir): void {
        $file = $dir() . '/credentials.json';
        check((new Credentials())->with(Environment::SANDBOX, ['code' => '82911327', 'key' => 'abcdefgh12345678'])->save($file), 'saved');
        same('600', substr(sprintf('%o', fileperms($file)), -3));
        $loaded = Credentials::load($file);
        same('TSS 82911327:abcdefgh12345678', $loaded->header(Environment::SANDBOX));
        same(null, $loaded->header(Environment::PRODUCTION));
        same('82911327 / key ending 5678', $loaded->hint(Environment::SANDBOX));
        check(!str_contains(print_r($loaded, true), 'abcdefgh'), 'never dumped');
        file_put_contents($file, '{"tss":{"production":{"code":"a b","key":"x"}}}');
        same(null, Credentials::load($file)->pair(Environment::PRODUCTION), 'broken pair ignored');
    },
    'whm: credentials saved, the key kept when left empty, removed on request, each pair tried' => static function () use ($dir): void {
        $d     = $dir();
        $guard = new FormGuard('/cpsess1234567890', 'root');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
        $tried = new ArrayObject();
        $app   = new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron', $d . '/autossl.json', $d . '/logs',
            credentialsFile: $d . '/credentials.json', checkCredentials: static function (string $mode, string $header) use ($tried): ?bool {
                $tried[] = $mode;

                return !str_contains($header, 'wrong');
            });
        $post  = static fn (array $fields): array => $fields + ['do' => 'credentials', FormGuard::FIELD => $guard->token('credentials')];

        $html = $app->handle('GET', ['page' => 'settings'], []);
        check(str_contains($html, 'Reseller API credentials') && str_contains($html, '(none saved)'), 'card shown');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['tss_code_production' => '12345678', 'tss_key_production' => 'SecretKey123456', 'tss_code_sandbox' => '', 'tss_key_sandbox' => '']));
        check(str_contains($html, 'Credentials saved') && str_contains($html, 'Live: accepted'), 'saved and tried');
        check(!str_contains($html, 'SecretKey123456'), 'the key is never shown again');
        check(str_contains($html, 'key ending 3456'), 'hint');
        same(['production'], $tried->getArrayCopy());

        $app->handle('POST', ['page' => 'settings'], $post(['tss_code_production' => '12345678', 'tss_key_production' => '']));
        same('TSS 12345678:SecretKey123456', Credentials::load($d . '/credentials.json')->header(Environment::PRODUCTION), 'empty key keeps the saved one');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['tss_code_production' => '99999999', 'tss_key_production' => '']));
        check(str_contains($html, 'Please enter the API key'), 'a new code needs its key');
        $html = $app->handle('POST', ['page' => 'settings'], $post(['tss_code_sandbox' => '1', 'tss_key_sandbox' => 'wrong-key-123']));
        check(str_contains($html, 'Test: NOT accepted'), 'a refused pair is shown');

        $app->handle('POST', ['page' => 'settings'], $post(['tss_remove_production' => '1']));
        same(null, Credentials::load($d . '/credentials.json')->pair(Environment::PRODUCTION), 'removed');

        $html = $app->handle('POST', ['page' => 'settings'], ['do' => 'credentials', 'tss_code_production' => '1', 'tss_key_production' => 'abcdefgh1']);
        check(str_contains($html, 'were not saved'), 'foreign form refused');
    },
];
