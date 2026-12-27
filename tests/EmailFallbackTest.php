<?php

declare(strict_types=1);

use SslPlugin\Alert\Alerts;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * A file or a DNS record is the first way to prove a name. Only when a DNS proof does not get through in time
 * does the background job change the name to an approval e-mail, once, and the owner is told.
 */
$token = rtrim(base64_encode(str_repeat('Fb7#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-fallback-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$uapi = static fn (string $dir): FakeUapi => new FakeUapi([
    'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
    // the DNS of the domain is kept somewhere else: the customer has to add the record
    'DNS::has_local_authority' => [['zone' => 'example.tld', 'domain' => 'example.tld', 'local_authority' => 0]],
]);
$order = static fn (array $domains, string $status = 'pending'): Snapshot
    => Snapshot::fromGateway(['order' => ['id' => 7, 'status' => $status], 'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => 'awaiting validation'], 'domains' => $domains]]]);
$dns  = static fn (string $name): array => ['name' => $name, 'method' => 'dns', 'approved' => false, 'validation' => ['host' => '_abc', 'type' => 'CNAME', 'value' => 'xyz.ca-validation.tld']];
$file = ['name' => 'example.tld', 'method' => 'http', 'approved' => false, 'validation' => ['file_name' => 'ABC123.txt', 'value' => 'hash']];
$make = static function (string $dir, FakeUapi $uapi, FakeTransport $transport, ?callable $more = null, ?\SslPlugin\Config $config = null, ?\Closure $lookup = null) use ($token): array {
    $store  = new AccountStore($dir, 'server-a');
    $record = Record::create();
    $record->token = $token;
    $record->stage = Snapshot::STAGE_PENDING;
    $record->names = ['example.tld'];
    $record->pendingSince = time();
    if ($more !== null) {
        $more($record);
    }
    $store->update(static fn (StoreData $d) => $d->put($record));

    return [new Prover(new Client($transport, new Environment(Environment::SANDBOX)), $store, new AccountDomains($uapi), new ProofFile($dir), new ProofDns($uapi), null, $config, $lookup), $store, $record->id];
};
$changes = static fn (FakeTransport $t): array => array_values(array_filter($t->sent, static fn (array $c): bool => str_contains($c['url'], '/validation/change')));

return [
    'fallback: a DNS proof within its time is left alone, and the waiting time is remembered' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(204, ''));
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport);

        $rows = $prover->prove($id, $order([$dns('example.tld')]), false, true)['names'];
        same('manual', $rows[0]['state']);
        same([], $changes($transport));
        $waits = $store->read()->get($id)->waits;
        same('dns', $waits['example.tld']['method']);
        check(abs($waits['example.tld']['since'] - time()) < 5, 'waiting since now');

        $prover->prove($id, $order([$dns('example.tld')]), false, true);
        same($waits['example.tld']['since'], $store->read()->get($id)->waits['example.tld']['since'], 'the start is kept');
    },
    'fallback: after eight hours a DNS proof is changed to an approval e-mail, once' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $old       = time() - Prover::DNS_TO_EMAIL_AFTER - 60;
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport, static function (Record $r) use ($old): void {
            $r->waits = ['example.tld' => ['method' => 'dns', 'since' => $old]];
        });

        // the page never changes the way by itself
        same('manual', $prover->prove($id, $order([$dns('example.tld')]))['names'][0]['state']);
        same([], $changes($transport));

        $rows = $prover->prove($id, $order([$dns('example.tld')]), false, true)['names'];
        same('email', $rows[0]['state']);
        same('admin@example.tld', $rows[0]['email']);
        $sent = $changes($transport);
        same(1, count($sent));
        same(['domain' => ['name' => 'example.tld', 'validation_method' => 'admin@example.tld']], json_decode((string)$sent[0]['body'], true));
        $record = $store->read()->get($id);
        same('admin@example.tld', $record->mailed['example.tld']['to']);
        same(null, $record->waits, 'no longer waiting for a DNS proof');

        // the customer goes back to a DNS record: not changed a second time
        $store->update(static function (StoreData $d) use ($id, $old): void {
            $r = $d->get($id);
            $r->waits = ['example.tld' => ['method' => 'dns', 'since' => $old]];
            $d->put($r);
        });
        same('manual', $prover->prove($id, $order([$dns('example.tld')]), false, true)['names'][0]['state']);
        same(1, count($changes($transport)));
    },
    'fallback: a wildcard name waits 65 minutes; the address is at the domain, not at the wildcard' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        [$prover, , $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
            $r->names = ['*.example.tld', 'example.tld'];
            $r->waits = [
                '*.example.tld' => ['method' => 'dns', 'since' => time() - Prover::WILDCARD_DNS_TO_EMAIL_AFTER - 60],
                'example.tld'   => ['method' => 'dns', 'since' => time() - Prover::WILDCARD_DNS_TO_EMAIL_AFTER - 60],
            ];
        });
        $rows = $prover->prove($id, $order([$dns('*.example.tld'), $dns('example.tld')]), false, true)['names'];
        same('email', $rows[0]['state']);
        same('admin@example.tld', $rows[0]['email']);
        same('manual', $rows[1]['state'], 'the plain name has eight hours');
        same(1, count($changes($transport)));
    },
    'fallback: a record the plugin could only place late gets its full time' => static function () use ($home, $make, $order, $dns, $changes): void {
        $dir  = $home();
        $uapi = new FakeUapi([
            'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
            'DNS::has_local_authority' => [['zone' => 'example.tld', 'domain' => 'example.tld', 'local_authority' => 1]],
            'DNS::parse_zone'          => [['type' => 'record', 'record_type' => 'SOA', 'line_index' => 3, 'dname_b64' => base64_encode('example.tld.'), 'data_b64' => array_map('base64_encode', ['ns1.host.tld.', 'root.host.tld.', '2026120501', '3600', '1800', '1209600', '86400'])]],
            'DNS::mass_edit_zone'      => ['new_serial' => '2026120502'],
        ]);
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        [$prover, $store, $id] = $make($dir, $uapi, $transport, static function (Record $r): void {
            $r->names = ['*.example.tld'];
            $r->waits = ['*.example.tld' => ['method' => 'dns', 'since' => time() - 5 * 3600]];
        });
        // the order is five hours old, the record goes in with this very run
        same('placed', $prover->prove($id, $order([$dns('*.example.tld')]), false, true)['names'][0]['state']);
        same([], $changes($transport));
        $placed = static function (int $ago) use ($store, $id): void {
            $store->update(static function (StoreData $d) use ($id, $ago): void {
                $r = $d->get($id);
                $r->proofs['*.example.tld']['placed_at'] = time() - $ago;
                $d->put($r);
            });
        };
        $placed(Prover::WILDCARD_DNS_TO_EMAIL_AFTER - 60);
        $prover->prove($id, $order([$dns('*.example.tld')]), false, true);
        same([], $changes($transport), 'the 65 minutes are not over');
        $placed(Prover::WILDCARD_DNS_TO_EMAIL_AFTER + 60);
        $rows = $prover->prove($id, $order([$dns('*.example.tld')]), false, true)['names'];
        same('email', $rows[0]['state']);
        check(!isset($rows[0]['dns']), 'the page no longer shows the record');
        same(1, count($changes($transport)));
    },
    'fallback: a record the customer adds late gets its full time from when it is first seen' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $there     = false;
        $asked     = 0;
        $lookup    = static function (string $name, int $type) use (&$there, &$asked): array {
            $asked++;

            return $there ? [['target' => 'xyz.ca-validation.tld']] : [];
        };
        $since = time() - Prover::WILDCARD_DNS_TO_EMAIL_AFTER + 120;
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport, static function (Record $r) use ($since): void {
            $r->names = ['*.example.tld'];
            $r->waits = ['*.example.tld' => ['method' => 'dns', 'since' => $since]];
        }, null, $lookup);
        $wait = static fn (): array => $store->read()->get($id)->waits['*.example.tld'];
        $set  = static function (array $with) use ($store, $id): void {
            $store->update(static function (StoreData $d) use ($id, $with): void {
                $r = $d->get($id);
                $r->waits['*.example.tld'] = array_replace_recursive($r->waits['*.example.tld'], $with);
                $d->put($r);
            });
        };
        $prover->prove($id, $order([$dns('*.example.tld')]), false, true);
        check(!isset($wait()['seen']), 'not there yet');

        // added two minutes before the time from the order is over
        $there = true;
        $prover->prove($id, $order([$dns('*.example.tld')]));
        check(!isset($wait()['seen']), 'only the background job notes it');
        $prover->prove($id, $order([$dns('*.example.tld')]), false, true);
        same('xyz.ca-validation.tld', $wait()['seen']['value']);
        same($since, $wait()['since'], 'the start of the waiting is kept');
        $set(['since' => time() - 3 * 3600]);
        $before = $asked;
        same('manual', $prover->prove($id, $order([$dns('*.example.tld')]), false, true)['names'][0]['state'], 'its time runs from the sight');
        same([], $changes($transport));
        same($before, $asked, 'a record seen once is not looked up again for this');

        // the full time after the sight is over
        $set(['seen' => ['at' => time() - Prover::WILDCARD_DNS_TO_EMAIL_AFTER - 60]]);
        same('email', $prover->prove($id, $order([$dns('*.example.tld')]), false, true)['names'][0]['state']);
        same(1, count($changes($transport)));
    },
    'fallback: a record nobody ever added, or that cannot be looked up, is given up as before' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $lookups = [
            'never added'     => static fn (string $name, int $type): array => [],
            'another value'   => static fn (string $name, int $type): array => [['target' => 'old.ca-validation.tld']],
            'lookup failed'   => static fn (string $name, int $type): array => throw new \RuntimeException('no answer'),
        ];
        foreach ($lookups as $what => $lookup) {
            $dir       = $home();
            $transport = new FakeTransport(new HttpResponse(200, '{}'));
            [$prover, , $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
                // seen earlier with a value the authority has replaced since: that sight counts no more
                $r->waits = ['example.tld' => ['method' => 'dns', 'since' => time() - Prover::DNS_TO_EMAIL_AFTER - 60, 'seen' => ['value' => 'old.ca-validation.tld', 'at' => time() - 60]]];
            }, null, $lookup);
            same('email', $prover->prove($id, $order([$dns('example.tld')]), false, true)['names'][0]['state'], $what);
            same(1, count($changes($transport)), $what);
        }
    },
    'fallback: a refused change keeps the DNS proof and is tried again an hour later' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(422, '{"message":"no"}'));
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
            $r->waits = ['example.tld' => ['method' => 'dns', 'since' => time() - Prover::DNS_TO_EMAIL_AFTER - 60]];
        });
        same('manual', $prover->prove($id, $order([$dns('example.tld')]), false, true)['names'][0]['state']);
        same(1, count($changes($transport)));
        same(null, $store->read()->get($id)->mailed);
        $prover->prove($id, $order([$dns('example.tld')]), false, true);
        same(1, count($changes($transport)), 'not again within the hour');
    },
    'fallback: a way with nothing to place is asked for again once, after ten minutes' => static function () use ($home, $uapi, $make, $order, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        $bare      = ['name' => 'example.tld', 'method' => 'http', 'approved' => false, 'validation' => ['file_name' => null, 'value' => null]];
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport);

        same('waiting', $prover->prove($id, $order([$bare]), false, true)['names'][0]['state']);
        same([], $changes($transport), 'not within the first ten minutes');

        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->waits = ['example.tld' => ['method' => 'http', 'since' => time() - Prover::DETAILS_AFTER - 5]];
            $d->put($r);
        });
        same([], $changes($transport));
        $prover->prove($id, $order([$bare]));
        same([], $changes($transport), 'the page never asks by itself');
        $prover->prove($id, $order([$bare]), false, true);
        $sent = $changes($transport);
        same(1, count($sent));
        same(['domain' => ['name' => 'example.tld', 'validation_method' => 'http']], json_decode((string)$sent[0]['body'], true));
        $prover->prove($id, $order([$bare]), false, true);
        same(1, count($changes($transport)), 'only once');
        check(isset($store->read()->get($id)->waits['example.tld']['asked']), 'remembered');
    },
    'fallback: what the ask brings is placed in the same run' => static function () use ($home, $uapi, $make, $order, $changes): void {
        $dir   = $home();
        $bare  = ['name' => 'example.tld', 'method' => 'http', 'approved' => false, 'validation' => ['file_name' => null, 'value' => null]];
        $after = new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => 'pending'], 'items' => [['type' => 'certificate', 'vendor' => ['status' => 'awaiting validation'],
            'domains' => [['name' => 'example.tld', 'method' => 'http', 'approved' => false, 'validation' => ['file_name' => 'ABC.txt', 'value' => 'proof']]]]]]));
        $transport = new FakeTransport([new HttpResponse(200, '{}'), $after, new HttpResponse(204, '')]);
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
            $r->waits = ['example.tld' => ['method' => 'http', 'since' => time() - Prover::DETAILS_AFTER - 5]];
        });
        $result = $prover->prove($id, $order([$bare]), false, true);
        same('placed', $result['names'][0]['state'], 'placed without waiting for the next run');
        check(!$result['asked'], 'the authority is not asked to look at once: a later run does that');
        same(1, count($changes($transport)));
        same(2, count($transport->sent), 'the ask and one read');
        check(is_file($dir . '/public_html/.well-known/pki-validation/ABC.txt'), 'the file is there');
        check(isset($store->read()->get($id)->waits['example.tld']['asked']), 'the ask is remembered');
    },
    'fallback: a DNS way without a value is asked for again once too' => static function () use ($home, $uapi, $make, $order, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(422, '{"message":"no"}'));
        $bare      = ['name' => 'example.tld', 'method' => 'dns', 'approved' => false, 'validation' => []];
        [$prover, , $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
            $r->waits = ['example.tld' => ['method' => 'dns', 'since' => time() - Prover::DETAILS_AFTER - 5]];
        });
        same('waiting', $prover->prove($id, $order([$bare]), false, true)['names'][0]['state'], 'a refusal changes nothing');
        $prover->prove($id, $order([$bare]), false, true);
        same(1, count($changes($transport)), 'a refused ask is not repeated');
    },
    'fallback: a file proof is never changed; a proven name and an issued order forget the waiting' => static function () use ($home, $uapi, $make, $order, $file, $changes): void {
        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(204, ''));
        [$prover, $store, $id] = $make($dir, $uapi($dir), $transport, static function (Record $r): void {
            $r->waits = ['example.tld' => ['method' => 'http', 'since' => time() - 3 * 86400]];
        });
        same('placed', $prover->prove($id, $order([$file]), false, true)['names'][0]['state']);
        same([], $changes($transport));
        same('http', $store->read()->get($id)->waits['example.tld']['method']);

        $prover->prove($id, $order([['approved' => true] + $file]), false, true);
        same(null, $store->read()->get($id)->waits, 'proven: no longer waiting');

        $record = $store->read()->get($id);
        $record->waits  = ['example.tld' => ['method' => 'dns', 'since' => 1]];
        $record->mailed = ['example.tld' => ['to' => 'admin@example.tld', 'at' => 1]];
        Redeemer::apply($record, $order([['approved' => true] + $file], 'active'));
        same(null, $record->waits);
        same(null, $record->mailed);
    },
    'fallback: the hosting provider sets the waiting times; 0 means never' => static function () use ($home, $uapi, $make, $order, $dns, $changes): void {
        $aged = static function (Record $r): void {
            $r->names = ['*.example.tld', 'example.tld'];
            $r->waits = ['*.example.tld' => ['method' => 'dns', 'since' => time() - 3 * 3600], 'example.tld' => ['method' => 'dns', 'since' => time() - 3 * 3600]];
        };
        $both = [$dns('*.example.tld'), $dns('example.tld')];

        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        [$prover]  = $make($dir, $uapi($dir), $transport, $aged, new \SslPlugin\Config(['dns_email_hours' => '2', 'wildcard_dns_email_minutes' => '0']));
        $id        = (new AccountStore($dir, 'server-a'))->read()->all()[0]->id;
        $rows      = $prover->prove($id, $order($both), false, true)['names'];
        same('manual', $rows[0]['state'], 'wildcard: never');
        same('email', $rows[1]['state'], 'two hours are over');

        $dir       = $home();
        $transport = new FakeTransport(new HttpResponse(200, '{}'));
        [$prover]  = $make($dir, $uapi($dir), $transport, $aged, new \SslPlugin\Config(['dns_email_hours' => '0', 'wildcard_dns_email_minutes' => '240']));
        $id        = (new AccountStore($dir, 'server-a'))->read()->all()[0]->id;
        $prover->prove($id, $order($both), false, true);
        same([], $changes($transport), 'neither: off, and four hours are not over');

        $config = new \SslPlugin\Config();
        same(8 * 3600, $config->dnsToEmailAfter());
        same(65 * 60, $config->wildcardDnsToEmailAfter());
        same(8 * 3600, (new \SslPlugin\Config(['dns_email_hours' => 'soon']))->dnsToEmailAfter(), 'nonsense = default');
        same(8 * 3600, (new \SslPlugin\Config(['dns_email_hours' => '500']))->dnsToEmailAfter(), 'too long = default');

        $form = \SslPlugin\Whm\Settings::fromForm(['dns_email_hours' => '012', 'wildcard_dns_email_minutes' => '0']);
        same([], $form['errors']);
        same('12', $form['values']['dns_email_hours']);
        same('0', $form['values']['wildcard_dns_email_minutes']);
        $bad = \SslPlugin\Whm\Settings::fromForm(['dns_email_hours' => '100', 'wildcard_dns_email_minutes' => '-5']);
        same(['dns_email_hours', 'wildcard_dns_email_minutes'], array_keys($bad['errors']));
        same('8', \SslPlugin\Whm\Settings::fromForm([])['values']['dns_email_hours'], 'a form without the fields keeps the default');
    },
    'fallback: the owner is told about the change to e-mail, and advised when a file waits over an hour' => static function () use ($token): void {
        $now    = time();
        $record = Record::create();
        $record->token        = $token;
        $record->stage        = Snapshot::STAGE_PENDING;
        $record->names        = ['example.tld'];
        $record->pendingSince = $now - 9 * 3600;
        $record->mailed       = ['example.tld' => ['to' => 'admin@example.tld', 'at' => $now - 60]];
        $data = new StoreData('s');
        $data->put($record);

        $due = Alerts::due($record, $data, $now);
        same(['tomail:' . ($now - 60)], array_keys($due));
        check(str_contains(implode(' ', $due['tomail:' . ($now - 60)]['lines']), 'admin@example.tld'), 'the address is named');
        $record->alerts = ['tomail:' . ($now - 60) => $now];
        same([], Alerts::due($record, $data, $now), 'told once');

        $record->mailed = null;
        $record->alerts = null;
        $record->pendingSince = $now - 2 * 3600;
        $record->waits  = ['example.tld' => ['method' => 'http', 'since' => $now - 1800]];
        same([], Alerts::due($record, $data, $now), 'half an hour is normal');
        $record->waits  = ['example.tld' => ['method' => 'http', 'since' => $now - Alerts::FILE_SLOW_AFTER - 1]];
        same(['slow:' . ($now - Alerts::FILE_SLOW_AFTER - 1)], array_keys(Alerts::due($record, $data, $now)));
        $record->waits  = ['example.tld' => ['method' => 'dns', 'since' => $now - 7200]];
        same([], Alerts::due($record, $data, $now), 'a DNS proof gets its own time before it is changed');
    },
];
