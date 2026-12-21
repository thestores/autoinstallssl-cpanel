<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Token;
use SslPlugin\Migration\Cleanup;
use SslPlugin\Migration\Mover;
use SslPlugin\Migration\OldCredentials;
use SslPlugin\Migration\OldStore;
use SslPlugin\Migration\OrderToken;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Redeemer;
use SslPlugin\Store\AccountStore;

// a 3.x pair as TheSSLStore hands it out: TokenID (10 hex + the order number in base64) and a 20-character TokenCode
$tokenId   = '0a1b2c3d4eNDU5NzE4';
$tokenCode = 'k3j4h5g6f7d8s9a0q1w2';
$home      = static function (array $rows): string {
    $dir = sys_get_temp_dir() . '/sslplugin-migrate-' . bin2hex(random_bytes(5));
    mkdir($dir . '/' . OldStore::FOLDER, 0700, true);
    mkdir($dir . '/public_html', 0755);
    file_put_contents($dir . '/' . OldStore::FOLDER . '/' . OldStore::FILE, json_encode($rows, JSON_PRETTY_PRINT));

    return (string)realpath($dir);
};

$conf = tempnam(sys_get_temp_dir(), 'spm');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld,DNS:www.example.tld\n");
$pair = static function (int $serial) use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    $issuer = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr    = openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']);
    $ca     = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test CA ' . $serial], $issuer, ['config' => $conf, 'digest_alg' => 'sha256']), null, $issuer, 300, ['config' => $conf, 'digest_alg' => 'sha256'], $serial + 100);
    openssl_x509_export(openssl_csr_sign($csr, $ca, $issuer, 200, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], $serial), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$theirs = $pair(1); // what 3.x installed, with the key it made in cPanel ("3x-key")
$other  = $pair(2); // a certificate the customer put on the website since

$cpanel = static function (string $dir, string $served) use ($theirs): FakeUapi {
    $state = new ArrayObject(['served' => $served, 'installs' => 0]);
    $fake  = new FakeUapi([
        'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
        'SSL::show_key'            => static fn (array $a): array => ['key' => $a['id'] === '3x-key' ? $theirs['key'] : ''],
        'SSL::list_keys'           => [['id' => '3x-key']],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => 'c1']],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'], 'key' => '', 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
            $state['installs']++;
            $state['served'] = $a['cert'];

            return [];
        },
    ]);
    $fake->state = $state;

    return $fake;
};
$issued = new HttpResponse(200, (string)json_encode(['order' => ['id' => 459718, 'status' => 'active'],
    'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => null], 'domains' => []]]]));
$ended  = new HttpResponse(200, (string)json_encode(['order' => ['id' => 459718, 'status' => 'cancelled'],
    'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => null], 'domains' => []]]]));
$files  = new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $theirs['cert']]]]));

$row = static fn (array $more = []): array => $more + [
    'store_order_id' => '459718', 'token_id' => $tokenId, 'token_code' => $tokenCode, 'domain_name' => 'example.tld',
    'key_id' => '3x-key', 'is_active' => 1, 'status' => 0, 'cert_expiry_date' => '2027-06-01',
];
$mover = static function (string $dir, FakeUapi $uapi, FakeTransport $transport): array {
    $store  = new AccountStore($dir, 'server-a');
    $client = new Client($transport, new Environment(Environment::SANDBOX));
    $sites  = new AccountDomains($uapi);

    return [new Mover(new OldStore($dir), $store, $client, new Redeemer($client, new Environment(Environment::SANDBOX), $store),
        new Installer($client, $store, new KeyService($uapi), $sites, new SiteCertificates($uapi)), $sites, new SiteCertificates($uapi), new KeyService($uapi)), $store];
};

return [
    'migrate: a 3.x TokenID and TokenCode make the token the customer gets today' => static function () use ($row, $tokenId, $tokenCode): void {
        $token = Mover::token($row());
        check($token !== null && $token->vendor() === Token::VENDOR_TSS, 'a TheSSLStore token');
        same(rtrim(base64_encode($tokenId . '#!' . $tokenCode), '='), $token->value());
        same(null, Mover::token($row(['token_code' => ''])), 'no code');
        same(null, Mover::token($row(['token_id' => 'short'])), 'not 40 characters together');
        same(null, Mover::token($row(['token_code' => "k3j4h5g6f7d8s9a0q1w\n"])), 'no control characters');
    },
    'migrate: what each 3.x row is, before anything changes' => static function () use ($home, $cpanel, $mover, $row, $theirs, $files): void {
        $dir = $home([
            '1' => $row(['store_order_id' => '1']),
            '2' => $row(['store_order_id' => '2', 'status' => 2]),
            '3' => $row(['store_order_id' => '3', 'status' => 1, 'is_active' => 0]),
            '4' => $row(['store_order_id' => '4', 'token_id' => '']),
            '5' => $row(['store_order_id' => '5', 'domain_name' => 'elsewhere.tld']),
            '6' => $row(['store_order_id' => '6', 'status' => 2, 'reissue_error_message' => Mover::MARK . ' on 2026-12-20']),
            '7' => $row(['store_order_id' => '7', 'is_active' => 0, 'domain_name' => 'www.example.tld']),
        ]);
        [$m] = $mover($dir, $cpanel($dir, $theirs['cert']), new FakeTransport(new SslPlugin\Gateway\TransportException('must not be called', false)));
        $states = array_column($m->look(), 'state', 'order');
        same(['1' => 'movable', '2' => 'replaced', '3' => 'movable', '4' => 'no_token', '5' => 'gone', '6' => 'moved', '7' => 'movable'], $states);
        same('example.tld', Mover::domain($row(['domain_name' => 'WWW.Example.tld'])), 'www. and case are dropped');
    },
    'migrate: an issued order moves with the certificate the website has, nothing is installed again' => static function () use ($home, $cpanel, $mover, $row, $theirs, $issued, $files): void {
        $dir  = $home(['459718' => $row(), '459000' => $row(['store_order_id' => '459000', 'status' => 2])]);
        $uapi = $cpanel($dir, $theirs['cert']);
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        $result = $m->move('459718');
        same('moved', $result['state'], $result['text']);
        $record = $store->read()->get($result['record']);
        check($record !== null, 'on the list');
        same('3x-key', $record->keyId, 'the key 3.x made');
        check(in_array('3x-key', $record->ownKeyIds, true), 'and now our own, so a later cleanup removes it');
        same(CertBundle::fingerprintOf($theirs['cert']), $record->installed['fingerprint'] ?? '', 'recorded as installed');
        same(0, $uapi->state['installs'], 'the website already serves it');
        $rows = (new OldStore($dir))->rows();
        same(2, $rows['459718']['status']);
        same(0, $rows['459718']['is_active']);
        check(str_starts_with($rows['459718']['reissue_error_message'], Mover::MARK), '3.x shows why');
        same($row(['store_order_id' => '459000', 'status' => 2]), $rows['459000'], 'the other row is untouched');
        same('moved', $m->look()[0]['state'], 'and it is not moved twice');
    },
    'migrate: a row 3.x rewrote at install (no key ID left) still moves, with the key found in cPanel made our own' => static function () use ($home, $cpanel, $mover, $row, $theirs, $issued, $files): void {
        $plain = $row();
        unset($plain['key_id']);
        $dir  = $home(['459718' => $plain]);
        $uapi = $cpanel($dir, $theirs['cert']);
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        $result = $m->move('459718');
        same('moved', $result['state'], $result['text']);
        $record = $store->read()->get($result['record']);
        same('3x-key', $record->keyId, 'found by matching the certificate');
        check(in_array('3x-key', $record->ownKeyIds, true), 'and our own');
        same(0, $uapi->state['installs']);
    },
    'migrate: the key is found among all of the account\'s keys, not only the first 60' => static function () use ($home, $cpanel, $mover, $row, $theirs, $issued, $files): void {
        $plain = $row();
        unset($plain['key_id']);
        $dir  = $home(['459718' => $plain]);
        $uapi = $cpanel($dir, $theirs['cert']);
        $many = array_map(static fn (int $n): array => ['id' => 'other-' . $n], range(1, 80));
        $uapi = new FakeUapi(['SSL::list_keys' => array_merge($many, [['id' => '3x-key']])] + (new ReflectionProperty(FakeUapi::class, 'answers'))->getValue($uapi));
        $uapi->state = new ArrayObject(['served' => $theirs['cert'], 'installs' => 0]);
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        $result = $m->move('459718');
        same('moved', $result['state'], $result['text']);
        same('3x-key', $store->read()->get($result['record'])->keyId);
    },
    'migrate: root reads a missing token by order number only when the website serves that order\'s certificate' => static function () use ($theirs, $other, $files, $tokenId, $tokenCode): void {
        $value  = rtrim(base64_encode($tokenId . '#!' . $tokenCode), '=');
        $order  = new HttpResponse(200, (string)json_encode(['items' => [['id' => '459718', 'token' => $value]]]));
        $env    = new Environment(Environment::SANDBOX);
        $served = static fn (string $cert): Closure => static fn (string $host): string => $host === 'www.example.tld' ? CertBundle::fingerprintOf($cert) : '';

        $wire  = new FakeTransport([$order, $files]);
        $found = (new OrderToken($wire, $env, 'Basic abc', $served($theirs['cert'])))->verified('459718', 'example.tld');
        check($found instanceof Token && $found->value() === $value, 'given: the website (www.) serves it');
        same('Basic abc', substr((string)array_values(array_filter($wire->sent[0]['headers'], static fn (string $h): bool => str_starts_with($h, 'Authorization: ')))[0], 15));
        check(str_ends_with($wire->sent[1]['url'], '/certificates/tls/459718/files'), 'files read by the order number too');

        $refused = (new OrderToken(new FakeTransport([$order, $files]), $env, 'Basic abc', $served($other['cert'])))->verified('459718', 'example.tld');
        check(is_string($refused) && str_contains($refused, 'does not use the certificate'), 'another certificate on the website: no token');
        $none = (new OrderToken(new FakeTransport(new SslPlugin\Gateway\TransportException('must not be called', false)), $env, null, $served($theirs['cert'])))->verified('459718', 'example.tld');
        check(is_string($none) && str_contains($none, 'no reseller API credentials'), 'no credentials saved');
        $foreign = (new OrderToken(new FakeTransport(new HttpResponse(404, '{}')), $env, 'Basic abc', $served($theirs['cert'])))->verified('459718', 'example.tld');
        check(is_string($foreign) && str_contains($foreign, 'another reseller account'), 'not an order of this reseller');
        $denied = (new OrderToken(new FakeTransport(new HttpResponse(401, '{}')), $env, 'Basic abc', $served($theirs['cert'])))->verified('459718', 'example.tld');
        check(is_string($denied) && str_contains($denied, 'not accepted'), 'credentials refused');
        $mixed = new HttpResponse(200, (string)json_encode(['items' => [['id' => '459999', 'token' => $value]]]));
        check(is_string((new OrderToken(new FakeTransport([$mixed, $files]), $env, 'Basic abc', $served($theirs['cert'])))->verified('459718', 'example.tld')), 'an answer for another order gives nothing');
        check(is_string((new OrderToken(new FakeTransport([$order, $files]), $env, 'Basic abc', $served($theirs['cert'])))->verified('45 97', 'example.tld')), 'only an order number is looked up');
    },
    'migrate: a row with no token moves with the token root read, and never installs anything with it' => static function () use ($home, $cpanel, $mover, $row, $theirs, $other, $issued, $files, $tokenId, $tokenCode): void {
        $given = Token::parse(rtrim(base64_encode($tokenId . '#!' . $tokenCode), '='));
        $bare  = $row(['token_id' => '', 'token_code' => '']);

        $dir  = $home(['459718' => $bare]);
        $uapi = $cpanel($dir, $theirs['cert']);
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        same('no_token', $m->look()[0]['state'], 'without root\'s token');
        $result = $m->moveAll(['459718' => $given])[0];
        same('moved', $result['state'], $result['text']);
        same(0, $uapi->state['installs']);
        same(2, (new OldStore($dir))->rows()['459718']['status']);

        $dir  = $home(['459718' => $bare]);
        $uapi = $cpanel($dir, $other['cert']); // since root looked, the website got another certificate (even a self-made one)
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        $result = $m->move('459718', $given);
        same('not_used', $result['state']);
        same(0, $uapi->state['installs'], 'not installed over it');
        same([], $store->read()->all(), 'and not kept');
        same(0, (new OldStore($dir))->rows()['459718']['status'], '3.x row untouched');
    },
    'migrate: a saved token the service refuses counts as no token' => static function () use ($home, $cpanel, $mover, $row, $theirs): void {
        $dir = $home(['459718' => $row()]);
        [$m, $store] = $mover($dir, $cpanel($dir, $theirs['cert']), new FakeTransport(new HttpResponse(401, '{"code":"AUX-1","message":"Authentication failed"}')));
        $result = $m->move('459718');
        same('no_token', $result['state'], $result['text']);
        same([], $store->read()->all());
        same(0, (new OldStore($dir))->rows()['459718']['status'], '3.x row untouched');
    },
    'migrate: an order whose website uses another certificate now is not moved' => static function () use ($home, $cpanel, $mover, $row, $other, $issued, $files): void {
        $dir  = $home(['459718' => $row()]);
        $uapi = $cpanel($dir, $other['cert']);
        [$m, $store] = $mover($dir, $uapi, new FakeTransport([$issued, $files, $files]));
        same('not_used', $m->move('459718')['state']);
        same([], $store->read()->all(), 'nothing kept here');
        same(0, $uapi->state['installs'], 'the website keeps its certificate');
        same($row(), (new OldStore($dir))->rows()['459718'], 'the 3.x row stays as it was');
    },
    'migrate: an ended order is not moved, and moveAll goes through every row' => static function () use ($home, $cpanel, $mover, $row, $theirs, $ended): void {
        $dir = $home(['459718' => $row(), '2' => $row(['store_order_id' => '2', 'status' => 2])]);
        [$m, $store] = $mover($dir, $cpanel($dir, $theirs['cert']), new FakeTransport($ended));
        same(['ended', 'replaced'], array_column($m->moveAll(), 'state'));
        same([], $store->read()->all());
        same(1, (new OldStore($dir))->rows()['459718']['is_active']);
    },
    'migrate: 3.x credentials are taken over only for a mode that has none here' => static function (): void {
        $dir  = sys_get_temp_dir() . '/sslplugin-oldcred-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        $key  = random_bytes(32);
        file_put_contents($dir . '/key', base64_encode($key) . "\n");
        $lock = static function (string $value) use ($key): string {
            $iv = random_bytes(12);
            $ct = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

            return 'enc:v1:' . base64_encode($iv . $tag . $ct);
        };
        file_put_contents($dir . '/settings.json', json_encode(['mode' => 'TEST', 'live' => ['partner_code' => 'LIVE1', 'auth_token' => $lock('live-secret-key-1')], 'test' => ['partner_code' => 'TEST1', 'auth_token' => $lock('test-secret-key-1')]]));
        $old = new OldCredentials($dir . '/settings.json', $dir . '/key');
        same(['code' => 'TEST1', 'key' => 'test-secret-key-1'], $old->pairs()[Environment::SANDBOX] ?? null, 'decrypted as 3.x does');

        (new Credentials())->with(Environment::PRODUCTION, ['code' => 'MINE', 'key' => 'my-own-key-123'])->save($dir . '/credentials.json');
        same(Environment::SANDBOX, $old->mode(), '3.x worked in test mode');
        same('', (new OldCredentials($dir . '/none.json', $dir . '/key'))->mode(), 'no settings, no mode');
        same(false, $old->allTaken($dir . '/credentials.json'), 'the test pair is not saved here yet');
        same([Environment::SANDBOX], $old->takeInto($dir . '/credentials.json'));
        same(true, $old->allTaken($dir . '/credentials.json'), 'every readable 3.x pair is saved here now');
        $now = Credentials::load($dir . '/credentials.json');
        same('MINE', $now->pair(Environment::PRODUCTION)['code'], 'a saved pair is never replaced');
        same('TEST1', $now->pair(Environment::SANDBOX)['code']);
        same([], $old->takeInto($dir . '/credentials.json'), 'nothing left to take');

        same([], (new OldCredentials($dir . '/settings.json', $dir . '/missing'))->pairs(), 'no key file: nothing readable');
    },
    'migrate: 3.x files go once every order is done with, or after the wait' => static function (): void {
        $now  = 2_000_000_000;
        $done = ['accounts' => ['a' => ['error' => '', 'rows' => [['state' => 'moved'], ['state' => 'ended']]], 'b' => ['error' => '', 'rows' => [['state' => 'replaced'], ['state' => 'gone'], ['state' => 'not_used']]]]];
        same(true, Cleanup::due($done, $now - Cleanup::SETTLE, $now, true), 'all done with');
        same(false, Cleanup::due($done, $now - 86400, $now, true), 'never sooner than a week after the first automatic move');
        same(false, Cleanup::due($done, $now - Cleanup::SETTLE, $now, false), 'never before the credentials are saved here');
        same(false, Cleanup::due($done, 0, $now, true), 'never before the first automatic move');
        foreach (['movable', 'no_token', 'failed'] as $open) {
            $wait = $done;
            $wait['accounts']['b']['rows'][] = ['state' => $open];
            same(false, Cleanup::due($wait, $now - Cleanup::SETTLE, $now, true), $open . ' keeps the files');
            same(true, Cleanup::due($wait, $now - Cleanup::WAIT, $now, true), $open . ': after the wait they go anyway');
        }
        $skipped = $done;
        $skipped['accounts']['c'] = ['error' => '', 'skipped' => 'suspended', 'rows' => []];
        same(false, Cleanup::due($skipped, $now - Cleanup::SETTLE, $now, true), 'a suspended account was not looked at');
        $broken = $done;
        $broken['accounts']['c'] = ['error' => 'no result', 'rows' => []];
        same(false, Cleanup::due($broken, $now - Cleanup::SETTLE, $now, true), 'an account gave no result');
    },
    'migrate: a 3.x list that cannot be changed is said, not reported as moved' => static function () use ($home, $cpanel, $mover, $row, $theirs, $issued, $files): void {
        $dir = $home(['459718' => $row()]);
        mkdir($dir . '/' . OldStore::FOLDER . '/' . OldStore::COPY); // the copy cannot be written: the list is left as it is
        [$m, $store] = $mover($dir, $cpanel($dir, $theirs['cert']), new FakeTransport([$issued, $files, $files]));
        $result = $m->move('459718');
        same(Mover::FAILED, $result['state']);
        check(str_contains($result['text'], 'next run tries again'), $result['text']);
        check($store->read()->get((string)$result['record']) !== null, 'taken over all the same');
        same(1, (new OldStore($dir))->rows()['459718']['is_active'], '3.x row unchanged');
    },
    'migrate: a 3.x list cut short is read from the copy and never taken for an empty one' => static function () use ($home, $row): void {
        $dir  = $home(['1' => $row(['store_order_id' => '1']), '2' => $row(['store_order_id' => '2'])]);
        $old  = new OldStore($dir);
        $list = $dir . '/' . OldStore::FOLDER . '/' . OldStore::FILE;
        check($old->change('1', static fn (array $r): array => ['is_active' => 0] + $r), 'changed');
        same(0, $old->rows()['1']['is_active']);
        file_put_contents($list, ''); // a crash while the list was rewritten
        check(!$old->readable(), 'not readable');
        same(['1', '2'], array_map('strval', array_keys($old->rows())), 'the copy is read');
        check(!$old->remove() && is_dir($dir . '/' . OldStore::FOLDER), 'the folder stays');
        file_put_contents($list, '{"1": {"store_ord');
        unlink($dir . '/' . OldStore::FOLDER . '/' . OldStore::COPY);
        same([], $old->rows(), 'nothing to read: nothing to move');
        check(!$old->remove() && is_dir($dir . '/' . OldStore::FOLDER), 'still not removed');
        check($old->change('2', static fn (array $r): array => $r) === false, 'and nothing written over it');
    },
    'migrate: an account\'s 3.x folder is deleted without following links' => static function (): void {
        $home = sys_get_temp_dir() . '/sslplugin-oldhome-' . bin2hex(random_bytes(5));
        $keep = $home . '-outside';
        mkdir($home . '/.autoinstallssl/sub', 0700, true);
        check((new OldStore($home))->hasFolder(), 'the folder is seen');
        mkdir($keep, 0700);
        file_put_contents($keep . '/precious', 'x');
        file_put_contents($home . '/.autoinstallssl/subscriptions.json', '{}');
        file_put_contents($home . '/.autoinstallssl/sub/log', 'x');
        symlink($keep, $home . '/.autoinstallssl/link');
        same(true, (new OldStore($home))->remove());
        check(!file_exists($home . '/.autoinstallssl'), 'the folder is gone');
        check(is_file($keep . '/precious'), 'a linked folder is left alone');
        check(!(new OldStore($home))->hasFolder(), 'no folder seen');
        same(true, (new OldStore($home))->remove(), 'nothing there: nothing to do');
        mkdir($home . '/real', 0700);
        file_put_contents($home . '/real/subscriptions.json', '{}');
        symlink($home . '/real', $home . '/.autoinstallssl');
        same(true, (new OldStore($home))->remove());
        check(!is_link($home . '/.autoinstallssl') && is_file($home . '/real/subscriptions.json'), 'a linked 3.x folder: only the link goes');
    },
];
