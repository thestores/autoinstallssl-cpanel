<?php

declare(strict_types=1);

use SslPlugin\Acme\AcmeSettings;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;

// CP-41: the host's ACME subscription for the AutoSSL provider "AutoInstall SSL (ACME)"
$dir = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-acme-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$hmac = 'c2VjcmV0LWhtYWMta2V5LWZvci10ZXN0cw';

return [
    'acme: settings are checked, saved root-only and the HMAC key never shown' => static function () use ($dir, $hmac): void {
        $d    = $dir();
        $file = $d . '/acme.json';
        same(null, AcmeSettings::directoryError('https://acme.example-ca.com/v2/DV'));
        same(null, AcmeSettings::directoryError('https://acme.example-ca.com'));
        check(AcmeSettings::directoryError('http://acme.example-ca.com/v2/DV') !== null, 'plain http refused');
        check(AcmeSettings::directoryError('https://acme.example-ca.com/v2?x=1') !== null, 'query refused');
        check(AcmeSettings::directoryError('https://acme.example-ca.com/"><script>') !== null, 'markup refused');
        check(AcmeSettings::kidError('a b') !== null, 'kid with a space');
        same('ab-_cd', AcmeSettings::normaliseHmac(' ab+/cd== '), 'plain base64 becomes base64url');

        check((new AcmeSettings('https://acme.example-ca.com/v2/DV', 'KeyId_1234', $hmac))->save($file), 'saved');
        same('600', substr(sprintf('%o', fileperms($file)), -3), 'root-only file');
        $loaded = AcmeSettings::load($file);
        check($loaded !== null && $loaded->kid === 'KeyId_1234', 'loaded');
        check(!str_contains($loaded->hint(), $hmac), 'hint without the HMAC key');
        check(!str_contains(print_r($loaded, true), $hmac), 'no HMAC key in a dump');

        file_put_contents($file, '{"directory":"http://x","kid":"a","hmac":"' . $hmac . '"}');
        same(null, AcmeSettings::load($file), 'broken settings ignored');

        file_put_contents($d . '/autossl.json', '{"provider":"AutoInstallSsl"}');
        check(AcmeSettings::active($d . '/autossl.json'), 'provider active');
        file_put_contents($d . '/autossl.json', '{"provider":"LetsEncrypt"}');
        check(!AcmeSettings::active($d . '/autossl.json'), 'other provider');
    },
    'whm: the ACME card saves, keeps the HMAC key when left empty, checks the address and removes' => static function () use ($dir, $hmac): void {
        $d       = $dir();
        $guard   = new FormGuard('/cpsess1234567890', 'root');
        $view    = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
        $answers = ['https://acme.example-ca.com/v2/DV' => true, 'https://wrong.example-ca.com' => false, 'https://down.example-ca.com' => null];
        file_put_contents($d . '/provider.pm', '1;');
        file_put_contents($d . '/acme-refused.json', '{"mail.example.com":1}');
        $app  = new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron', $d . '/autossl.json', $d . '/logs',
            acmeFile: $d . '/acme.json', acmeRefusedFile: $d . '/acme-refused.json', acmeProviderFile: $d . '/provider.pm',
            checkAcmeDirectory: static fn (string $url): ?bool => array_key_exists($url, $answers) ? $answers[$url] : false);
        $post = static fn (array $fields): array => $fields + ['do' => 'acme', FormGuard::FIELD => $guard->token('acme')];

        $html = $app->handle('GET', ['page' => 'settings'], []);
        check(str_contains($html, 'ACME subscription for AutoSSL') && str_contains($html, 'no subscription saved'), 'card shown');
        check(!str_contains($html, 'cannot be added on this server'), 'provider installed');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => $hmac]));
        check(str_contains($html, 'ACME subscription saved') && str_contains($html, 'Manage AutoSSL'), 'saved, next step named');
        check(!str_contains($html, $hmac), 'the HMAC key is never shown again');
        check(str_contains($html, 'key ID ending 1234'), 'hint');
        check(!is_file($d . '/acme-refused.json'), 'names refused under other keys forgotten');

        $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => '']));
        check((new AcmeSettings('https://acme.example-ca.com/v2/DV', 'KeyId_1234', $hmac))->sameKeysAs(AcmeSettings::load($d . '/acme.json')), 'empty HMAC keeps the saved key');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => '', 'acme_caa' => 'Sectigo.com']));
        same('sectigo.com', AcmeSettings::load($d . '/acme.json')->caa, 'CAA domain saved with the kept key');
        check(str_contains($html, 'CAA sectigo.com') && str_contains($html, 'value="sectigo.com"'), 'shown');
        check((new AcmeSettings('https://acme.example-ca.com/v2/DV', 'KeyId_1234', $hmac))->sameKeysAs(AcmeSettings::load($d . '/acme.json')), 'key still kept');
        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => '', 'acme_caa' => 'issue "x"']));
        check(str_contains($html, 'plain domain name'), 'a CAA record is not a domain');
        same('sectigo.com', AcmeSettings::load($d . '/acme.json')->caa, 'nothing changed');
        $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => '']));
        same('', AcmeSettings::load($d . '/acme.json')->caa, 'emptied: taken from the host again');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'OtherKey', 'acme_hmac' => '']));
        check(str_contains($html, 'Please enter the EAB HMAC key'), 'a new key ID needs its HMAC key');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://wrong.example-ca.com', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => $hmac]));
        check(str_contains($html, 'No ACME server answers at this address'), 'not an ACME server');
        same('https://acme.example-ca.com/v2/DV', AcmeSettings::load($d . '/acme.json')->directory, 'nothing changed');

        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_directory' => 'https://down.example-ca.com', 'acme_kid' => 'KeyId_1234', 'acme_hmac' => $hmac]));
        check(str_contains($html, 'could not be reached just now'), 'saved unchecked when the server does not answer');

        file_put_contents($d . '/autossl.json', '{"provider":"AutoInstallSsl"}');
        $html = $app->handle('POST', ['page' => 'settings'], $post(['acme_remove' => '1']));
        check(str_contains($html, 'ACME subscription removed') && str_contains($html, 'will fail until'), 'removing an active subscription warns');
        same(null, AcmeSettings::load($d . '/acme.json'), 'removed');

        $html = $app->handle('POST', ['page' => 'settings'], ['do' => 'acme', 'acme_directory' => 'https://acme.example-ca.com/v2/DV', 'acme_kid' => 'k', 'acme_hmac' => $hmac]);
        check(str_contains($html, 'was not saved'), 'foreign form refused');
    },
    'packaging: the AutoSSL provider builds on the Let\'s Encrypt provider and keeps its secrets out of the log' => static function (): void {
        $pm = (string)file_get_contents(dirname(__DIR__) . '/packaging/autossl/AutoInstallSsl.pm');
        check(str_contains($pm, 'package Cpanel::SSL::Auto::Provider::AutoInstallSsl;'), 'namespace AutoSSL looks for');
        check(str_contains($pm, 'use parent qw( Cpanel::SSL::Auto::Provider::LetsEncrypt );'), 'built on the Let\'s Encrypt provider');
        check(str_contains($pm, "'/var/cpanel/autoinstallssl'"), 'reads the plugin folder');
        check(preg_match('/->log\([^;]*(hmac|kid|key_pem)/i', $pm) === 0, 'no key in a log line');
        $install = (string)file_get_contents(dirname(__DIR__) . '/packaging/install.sh');
        check(str_contains($install, 'packaging/autossl/AutoInstallSsl.pm'), 'installed');
        check(str_contains((string)file_get_contents(dirname(__DIR__) . '/packaging/uninstall.sh'), 'Provider/AutoInstallSsl.pm'), 'removed on uninstall');
    },
];
