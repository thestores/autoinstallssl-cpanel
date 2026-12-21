<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\EnrollException;
use SslPlugin\Order\EnrollInputException;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

$tss  = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-test-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$rsa = '';
openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $rsa);
$ec = '';
openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $ec);

$uapi = static fn (array $more = []): FakeUapi => new FakeUapi($more + [
    'DomainInfo::domains_data'         => [
        ['domain' => 'shop.example.tld', 'type' => 'sub_domain', 'documentroot' => '/home/a/shop'],
        ['domain' => 'Example.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/public_html'],
        ['domain' => 'other.tld', 'type' => 'addon_domain', 'documentroot' => '/home/a/other'],
    ],
    'Variables::get_user_information' => ['contact_email' => 'owner@example.tld'],
    'SSL::generate_key'               => ['id' => 'key-1', 'created' => 1],
    'SSL::show_key'                   => ['key' => $rsa],
]);
$form = ['domain' => 'example.tld', 'proof' => 'auto', 'first_name' => 'Anna', 'last_name' => 'Ozola', 'email' => 'anna@example.tld', 'phone' => '+371 2000 0000'];

$placed = ['order' => ['id' => 7, 'status' => 'pending', 'total_amount' => 41.73],
    'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => 'awaiting validation (full)'],
        'domains' => [['name' => 'example.tld', 'method' => 'https', 'approved' => false, 'validation' => ['file_name' => 'A.txt', 'value' => 'x']]]]]];
$empty = $placed;
$empty['items'][0]['domains'] = [];
$ok    = static fn (array $body): HttpResponse => new HttpResponse(200, (string)json_encode($body));

$setup = static function (string $dir, string $token): string {
    $r = Record::create();
    $r->token = $token;
    $r->stage = Snapshot::STAGE_NEW;
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($r));

    return $r->id;
};
$enroller = static function (string $dir, FakeTransport $transport, FakeUapi $u): Enroller {
    return new Enroller(new Client($transport, new Environment(Environment::SANDBOX)), new AccountStore($dir, 's'), new KeyService($u));
};

return [
    'csr: built locally with the domain as its only field, for RSA and ECDSA keys' => static function () use ($rsa, $ec): void {
        foreach ([$rsa, $ec] as $key) {
            $csr = LocalCsr::build($key, 'Example.TLD');
            check(str_contains($csr, 'BEGIN CERTIFICATE REQUEST'), 'a request comes back');
            same(['commonName' => 'example.tld'], LocalCsr::subject($csr), 'no placeholder country or city');
            check(LocalCsr::matchesKey($csr, $key), 'made for this key');
        }
        check(!LocalCsr::matchesKey(LocalCsr::build($rsa, 'example.tld'), $ec), 'another key does not match');
        throws(\SslPlugin\Panel\PanelException::class, static fn () => LocalCsr::build('not a key', 'example.tld'));
        throws(InvalidArgumentException::class, static fn () => LocalCsr::build($rsa, 'bad name'));
    },
    'domains: main domain first; www and wildcard belong to their domain' => static function () use ($uapi): void {
        $d = new AccountDomains($uapi());
        same(['example.tld', 'other.tld', 'shop.example.tld'], $d->names());
        same('/home/a/public_html', $d->owner('www.example.tld')['root']);
        same('example.tld', $d->owner('*.example.tld')['name']);
        same(null, $d->owner('evil.tld'));
        same(null, $d->owner('*.www.example.tld'));
        same('owner@example.tld', $d->contactEmail());
    },
    'form: a simple order is one name; the phone is tidied' => static function () use ($uapi, $form): void {
        $r = EnrollRequest::fromForm($form, new AccountDomains($uapi()));
        same(['example.tld'], $r->names());
        same('+37120000000', $r->contact['phone']);
        $body = $r->toGateway();
        same(['name' => 'example.tld', 'validation_method' => 'http'], $body['common_name']);
        check(!isset($body['alternative_names']), 'no extra names unless chosen');
        $two = EnrollRequest::fromForm(['more' => ['www.example.tld']] + $form, new AccountDomains($uapi()))->toGateway();
        same([['name' => 'www.example.tld', 'validation_method' => 'http']], $two['alternative_names']);
        same('Administrator', $body['contacts']['technical']['title']);
        same('anna@example.tld', $body['contacts']['administrator']['email']);
    },
    'form: a wildcard is proven by DNS and gets no www' => static function () use ($uapi, $form): void {
        $r = EnrollRequest::fromForm(['wildcard' => '1', 'more' => ['other.tld', 'example.tld']] + $form, new AccountDomains($uapi()));
        same(['*.example.tld', 'other.tld', 'example.tld'], $r->names());
        same('dns', $r->toGateway()['common_name']['validation_method']);
        same('http', $r->methodFor('other.tld'));
        same(EnrollInputException::class, get_class(throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(['wildcard' => '1', 'proof' => 'http'] + $form, new AccountDomains($uapi())))));
    },
    'form: the product decides whether the main name may or must be a wildcard (G2, TSS orders)' => static function () use ($uapi, $form): void {
        $no   = ['validation' => 'DV', 'wildcard' => 'no', 'dcv' => ['http']];
        $only = ['validation' => 'DV', 'wildcard' => 'only', 'dcv' => ['dns-txt']];
        same(['example.tld'], EnrollRequest::fromForm(['wildcard' => '1'] + $form, new AccountDomains($uapi()), null, $no)->names(), 'not a wildcard product');
        same(['*.example.tld'], EnrollRequest::fromForm($form, new AccountDomains($uapi()), null, $only)->names(), 'wildcard-only product');
        same(['*.example.tld'], EnrollRequest::fromForm(['wildcard' => '1'] + $form, new AccountDomains($uapi()), null, ['wildcard' => 'yes'])->names(), 'the customer\'s choice');
        same(['example.tld'], EnrollRequest::fromForm($form, new AccountDomains($uapi()), null, ['wildcard' => 'yes'])->names());
    },
    'form: OV / EV orders ask for the organisation and send it with the order and in the request (CP-33)' => static function () use ($uapi, $form, $rsa): void {
        $ov  = ['validation' => 'OV', 'wildcard' => 'no', 'dcv' => ['http']];
        $e   = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm($form, new AccountDomains($uapi()), null, $ov));
        same(['org_name', 'org_address', 'org_city', 'org_region', 'org_postal', 'org_country'], array_keys($e->errors), 'each missing field named, phone falls back to the contact');
        $org = ['org_name' => ' Example  Ltd ', 'org_address' => 'Main street 1', 'org_city' => 'Riga', 'org_region' => 'Riga', 'org_postal' => 'LV-1010', 'org_country' => 'lv'];
        $r   = EnrollRequest::fromForm($org + $form, new AccountDomains($uapi()), null, $ov);
        $body = $r->toGateway();
        same('Example Ltd', $body['contacts']['organization']['name'], 'spaces tidied');
        same('LV', $body['contacts']['organization']['country']);
        same($body['contacts']['administrator']['phone'], $body['contacts']['organization']['phone'], 'the contact\'s phone when none is given');
        same('', $body['contacts']['organization']['address_line_2']);
        same($body['contacts']['organization'], $r->choices()['organization'], 'kept for the renewal form');
        same(['countryName' => 'LV', 'stateOrProvinceName' => 'Riga', 'localityName' => 'Riga', 'organizationName' => 'Example Ltd'], $r->csrSubject());
        same(['commonName' => 'example.tld'] + $r->csrSubject(), LocalCsr::subject(LocalCsr::build($rsa, 'example.tld', $r->csrSubject())), 'the request names the organisation');
        $bad = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(['org_country' => 'Latvia', 'org_phone' => 'x1'] + $org + $form, new AccountDomains($uapi()), null, $ov));
        same(['org_country', 'org_phone'], array_keys($bad->errors));
        $dv = EnrollRequest::fromForm($org + $form, new AccountDomains($uapi()), null, ['validation' => 'DV'] + $ov);
        check(!isset($dv->toGateway()['contacts']['organization']) && $dv->csrSubject() === [] && !isset($dv->choices()['organization']), 'DV: no organisation anywhere');
        check(!isset(EnrollRequest::fromForm($org + $form, new AccountDomains($uapi()))->toGateway()['contacts']['organization']), 'product not known: none');
    },
    'snapshot: the product block the relay adds is read; without it nothing is known' => static function (): void {
        $answer = ['order' => ['status' => 'pending'], 'items' => [['type' => 'certificate', 'product_id' => 'x', 'product' => ['validation' => 'ov', 'dcv' => ['email', 'DNS-TXT'], 'common_name' => ['wildcard_allowed' => true, 'single_allowed' => false]]]]];
        same(['validation' => 'OV', 'wildcard' => 'only', 'dcv' => ['email', 'dns-txt']], Snapshot::fromGateway($answer)->product);
        $answer['items'][0]['product']['common_name'] = ['wildcard_allowed' => false];
        same('no', Snapshot::fromGateway($answer)->product['wildcard']);
        unset($answer['items'][0]['product']);
        same(null, Snapshot::fromGateway($answer)->product);
    },
    'form: names outside the account and bad contact details are refused, each on its field' => static function () use ($uapi, $form): void {
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(
            ['domain' => 'evil.tld', 'more' => ['also-evil.tld'], 'email' => 'nope', 'phone' => '12', 'first_name' => '', 'key_type' => 'rsa-512', 'proof' => 'magic'] + $form,
            new AccountDomains($uapi()),
        ));
        same(['domain', 'more', 'key_type', 'proof', 'first_name', 'email', 'phone'], array_keys($e->errors));
    },
    'enroll: key, request and order; the record ends with key, names and the Gateway state' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok, $rsa): void {
        $dir       = $home();
        $id        = $setup($dir, $tss);
        $u         = $uapi();
        $transport = new FakeTransport($ok($placed));
        $record    = $enroller($dir, $transport, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u)));

        same('key-1', $record->keyId);
        same(['key-1'], $record->ownKeyIds);
        same(Snapshot::STAGE_PENDING, $record->stage);
        same(null, $record->operation);
        same(['example.tld'], $record->names, 'names as the Gateway reports them');

        same('PUT', $transport->sent[0]['method']);
        same(Client::WRITE_TIMEOUT, $transport->sent[0]['timeout']);
        $sent = json_decode((string)$transport->sent[0]['body'], true);
        check(LocalCsr::matchesKey($sent['csr'], $rsa), 'the request sent belongs to the new key');
        same('example.tld', $sent['common_name']['name']);
        check(!str_contains((string)$transport->sent[0]['body'], 'PRIVATE KEY'), 'the private key never leaves the server');
        check(!str_contains((string)file_get_contents($dir . '/.sslplugin/store.json'), 'PRIVATE KEY'), 'and is not in the store');
    },
    'enroll: a name asked to be proven with a DNS record is noted on the record' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok): void {
        $dir     = $home();
        $id      = $setup($dir, $tss);
        $u       = $uapi();
        $request = EnrollRequest::fromForm($form + ['more' => ['shop.example.tld']], new AccountDomains($u))->withDns(['shop.example.tld']);
        $record  = $enroller($dir, new FakeTransport($ok($placed)), $u)->enroll($id, $request);
        same(['shop.example.tld'], array_keys($record->waits ?? []));
        same('dns', $record->waits['shop.example.tld']['want']);

        $dir2 = $home();
        $id2  = $setup($dir2, $tss);
        same(null, $enroller($dir2, new FakeTransport($ok($placed)), $u)->enroll($id2, EnrollRequest::fromForm($form, new AccountDomains($u)))->waits, 'nothing noted for a file');
    },
    'enroll: a clear refusal closes the step and frees the key for cleanup' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form): void {
        $dir = $home();
        $id  = $setup($dir, $tss);
        $u   = $uapi();
        $e   = throws(EnrollException::class, static fn () => $enroller($dir, new FakeTransport(new HttpResponse(422, '{"code":"VAL-1","message":"Vendor returns error: CSR is invalid"}')), $u)
            ->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check(!$e->unconfirmed, 'a refusal is certain');
        check(!str_contains($e->getMessage(), 'Vendor returns error'), 'cleaned for the customer');
        $record = (new AccountStore($dir, 's'))->read()->get($id);
        same(null, $record->operation);
        same('', $record->keyId);
        same(['key-1'], $record->ownKeyIds, 'the key is still tracked');
        same([], $record->keysInUse(), 'but no longer needed');
        same(Snapshot::STAGE_NEW, $record->stage, 'the customer can try again');
    },
    'enroll: no answer, but the order turns out placed: counted as done' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok): void {
        $dir    = $home();
        $id     = $setup($dir, $tss);
        $u      = $uapi();
        $record = $enroller($dir, new FakeTransport([new TransportException('timeout', true), $ok($placed)]), $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u)));
        same(Snapshot::STAGE_PENDING, $record->stage);
        same('key-1', $record->keyId);
    },
    'enroll: no answer and no trace of the order: the step stays open, a second try is held back, settle finishes it' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $empty, $ok): void {
        $dir   = $home();
        $id    = $setup($dir, $tss);
        $u     = $uapi();
        $store = new AccountStore($dir, 's');
        $e     = throws(EnrollException::class, static fn () => $enroller($dir, new FakeTransport([new TransportException('timeout', true), $ok($empty)]), $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check($e->unconfirmed, 'the outcome is unknown');
        $record = $store->read()->get($id);
        same(Enroller::OPERATION, $record->operation['name']);
        same(['key-1'], $record->keysInUse(), 'the key is protected while unknown');

        $second = new FakeTransport($ok($empty));
        $again  = throws(EnrollException::class, static fn () => $enroller($dir, $second, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check(str_contains($again->getMessage(), 'being set up right now'), 'no second order while the first is unknown');
        same(['GET'], array_column($second->sent, 'method'), 'only looked');

        // still empty a moment later: nothing changes yet
        same(Enroller::OPERATION, $enroller($dir, new FakeTransport($ok($empty)), $u)->settle($id)->operation['name']);
        // the order shows up: the record is completed with the key of that attempt
        $done = $enroller($dir, new FakeTransport($ok($placed)), $u)->settle($id);
        same(null, $done->operation);
        same('key-1', $done->keyId);
        same(Snapshot::STAGE_PENDING, $done->stage);
    },
    'enroll: a second try after five minutes first settles the first one, never orders blind' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok): void {
        $dir   = $home();
        $id    = $setup($dir, $tss);
        $u     = $uapi();
        $store = new AccountStore($dir, 's');
        $open  = static function () use ($store, $id): void {
            $store->update(static function (StoreData $d) use ($id): void {
                $r = $d->get($id);
                $r->begin(Enroller::OPERATION, 't', ['key_id' => 'key-9', 'key_type' => 'rsa2048']);
                $r->ownsKey('key-9');
                $r->operation['started_at'] = time() - 600;
                $d->put($r);
            });
        };

        // the Gateway cannot be asked: whether the first was placed is unknown, so no second order
        $open();
        $down = new FakeTransport(new TransportException('down', false));
        $e    = throws(EnrollException::class, static fn () => $enroller($dir, $down, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check(str_contains($e->getMessage(), 'being set up right now'), 'held back');
        same([], array_values(array_filter(array_column($down->sent, 'method'), static fn (string $m): bool => $m !== 'GET')), 'nothing sent but a look');
        check(in_array('key-9', $store->read()->get($id)->keysInUse(), true), 'the first key is still protected');

        // the first one was placed after all: the record takes it with its key, nothing is ordered again
        $look = new FakeTransport($ok($placed));
        $e    = throws(EnrollException::class, static fn () => $enroller($dir, $look, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check(str_contains($e->getMessage(), 'already set up'), 'says so');
        same(['GET'], array_column($look->sent, 'method'));
        $record = $store->read()->get($id);
        same('key-9', $record->keyId);
        same(Snapshot::STAGE_PENDING, $record->stage);
        same(null, $record->operation);
    },
    'enroll: an order that never appears is given up after five minutes, its key kept a week' => static function () use ($home, $tss, $setup, $enroller, $uapi, $empty, $ok): void {
        $dir   = $home();
        $id    = $setup($dir, $tss);
        $store = new AccountStore($dir, 's');
        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->begin(Enroller::OPERATION, 't', ['key_id' => 'key-9']);
            $r->operation['started_at'] = time() - 600;
            $d->put($r);
        });
        $record = $enroller($dir, new FakeTransport($ok($empty)), $uapi())->settle($id);
        same(null, $record->operation);
        same(Snapshot::STAGE_NEW, $record->stage);
        check(in_array('key-9', $record->keysInUse(), true), 'kept: the authority may still issue for it');
        $record->heldKeys['key-9'] = time() - 1;
        same([], $record->keysInUse(), 'free once the week is over');
    },
    'enroll: cPanel cannot make a key: nothing is sent' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok): void {
        $dir       = $home();
        $id        = $setup($dir, $tss);
        $u         = $uapi(['SSL::generate_key' => new UapiException('SSL::generate_key', ['Disk quota exceeded.'])]);
        $transport = new FakeTransport($ok($placed));
        $e         = throws(EnrollException::class, static fn () => $enroller($dir, $transport, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        check(str_contains($e->getMessage(), 'Disk quota exceeded.'), 'cPanel\'s reason is shown');
        same([], $transport->sent);
        same(null, (new AccountStore($dir, 's'))->read()->get($id)->operation);
    },
    'enroll: a certificate that is already set up is not ordered twice' => static function () use ($home, $tss, $setup, $enroller, $uapi, $form, $placed, $ok): void {
        $dir = $home();
        $id  = $setup($dir, $tss);
        $u   = $uapi();
        $enroller($dir, new FakeTransport($ok($placed)), $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u)));
        $transport = new FakeTransport($ok($placed));
        throws(EnrollException::class, static fn () => $enroller($dir, $transport, $u)->enroll($id, EnrollRequest::fromForm($form, new AccountDomains($u))));
        same([], $transport->sent);
    },
    'page: the configure form lists the domains, and a good form places the order' => static function () use ($home, $tss, $setup, $uapi, $form, $placed, $ok): void {
        $dir   = $home();
        $id    = $setup($dir, $tss);
        $guard = new FormGuard('/cpsess1', 'alice');
        $app   = static fn (FakeTransport $t): CpanelApp => new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)), new Config(), $guard,
            new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $uapi());

        $page = $app(new FakeTransport($ok($placed)))->handle('GET', ['page' => 'configure', 'id' => $id], []);
        check(str_contains($page, 'example.tld') && str_contains($page, 'Main domain') && str_contains($page, 'owner@example.tld'), 'domains and the cPanel contact e-mail');

        $bad = $app(new FakeTransport($ok($placed)))->handle('POST', ['page' => 'configure', 'id' => $id], ['email' => '"><b>x'] + $form + [FormGuard::FIELD => $guard->token('configure:' . $id)]);
        check(str_contains($bad, 'Please enter a valid e-mail address.') && !str_contains($bad, '"><b>x'), 'field error, value escaped');
        check(str_contains($bad, 'value="Anna"'), 'the other fields keep their values');

        $forged = $app(new FakeTransport($ok($placed)))->handle('POST', ['page' => 'configure', 'id' => $id], $form);
        check(str_contains($forged, 'Nothing was sent'), 'without our form field nothing is ordered');
        same(Snapshot::STAGE_NEW, (new AccountStore($dir, 's'))->read()->get($id)->stage);

        $done = $app(new FakeTransport($ok($placed)))->handle('POST', ['page' => 'configure', 'id' => $id], $form + [FormGuard::FIELD => $guard->token('configure:' . $id)]);
        check(str_contains($done, 'Order placed') && str_contains($done, 'Needs your action') && str_contains($done, 'Check again'), 'lands on the certificate with its proof state');
        check(!str_contains($done, 'Choose what to protect'), 'no second set-up offered');
    },
];
