<?php

declare(strict_types=1);

use SslPlugin\Order\Snapshot;
use SslPlugin\Store\Record;
use SslPlugin\View\LeftOut;

$issued = static function (array $ordered, array $onCert, string $stage = Snapshot::STAGE_ISSUED): Record {
    $r            = Record::create();
    $r->stage     = $stage;
    $r->names     = $ordered;
    $r->installed = $onCert === [] ? null : ['names' => $onCert, 'not_after' => time() + 86400, 'sites' => []];

    return $r;
};
$nowhere  = static fn (string $host): bool => false;
$anywhere = static fn (string $host): bool => true;

return [
    'left out: every ordered name on the certificate -> nothing to say' => static function () use ($issued, $nowhere): void {
        same(null, LeftOut::of($issued(['example.tld', 'www.example.tld'], ['www.example.tld', 'EXAMPLE.tld']), $nowhere), 'case does not matter');
        same(null, LeftOut::of($issued(['shop.example.tld'], ['*.example.tld']), $nowhere), 'covered by a wildcard one level above');
    },
    'left out: a www name the authority skipped, with and without an address record' => static function () use ($issued, $nowhere, $anywhere): void {
        $r = $issued(['example.tld', 'www.example.tld'], ['example.tld']);
        same(['names' => ['www.example.tld'], 'pointed' => false], LeftOut::of($r, $nowhere), 'no address record');
        same(['names' => ['www.example.tld'], 'pointed' => true], LeftOut::of($r, $anywhere), 'points somewhere');
        $asked = [];
        LeftOut::of($issued(['*.example.tld', 'a.b.example.tld'], ['example.tld']), static function (string $h) use (&$asked): bool {
            $asked[] = $h;
            return false;
        });
        same(['example.tld', 'a.b.example.tld'], $asked, 'a wildcard is looked up without "*."; two levels down is not covered');
    },
    'left out: nothing said before the certificate is issued and installed' => static function () use ($issued, $nowhere): void {
        same(null, LeftOut::of($issued(['example.tld', 'www.example.tld'], []), $nowhere), 'not installed');
        same(null, LeftOut::of($issued(['example.tld', 'www.example.tld'], ['example.tld'], Snapshot::STAGE_PENDING), $nowhere), 'a replacement is on its way');
    },
];
