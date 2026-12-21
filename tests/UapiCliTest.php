<?php

declare(strict_types=1);

use SslPlugin\Cpanel\UapiCli;

// a stand-in for cPanel's uapi command: notes its command line and its input, answers like uapi
$fake = static function (bool $readsInput): array {
    // not in the temp folder: cPanel mounts /tmp without the right to run programs
    $dir = dirname(__DIR__) . '/.uapi-test-' . bin2hex(random_bytes(5));
    mkdir($dir);
    $honour = $readsInput ? '1' : '0';
    file_put_contents($dir . '/uapi', <<<SH
#!/bin/sh
printf '%s\\n' "\$*" >> "$dir/argv"
IN=""; case "\$*" in *--input=json*) IN=\$(cat) ;; esac
printf '%s\\n' "\$IN" >> "$dir/stdin"
case "\$*" in
  *fetch_best_for_domain*) if [ "$honour" = 1 ] && [ -n "\$IN" ]; then S=1; else S=0; fi
    printf '{"result":{"status":%s,"data":{},"errors":null,"messages":null}}' "\$S" ;;
  *) printf '{"result":{"status":1,"data":{"ok":1},"errors":null,"messages":null}}' ;;
esac
SH);
    chmod($dir . '/uapi', 0755);

    return [$dir, new UapiCli($dir . '/uapi', 20)];
};
$reset = static function (): void {
    (new ReflectionProperty(UapiCli::class, 'readsInput'))->setValue(null, null);
};

return [
    'arguments go on standard input, never on the command line' => static function () use ($fake, $reset): void {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        $reset();
        [$dir, $uapi] = $fake(true);
        same(['ok' => 1], $uapi->call('SSL', 'install_ssl', ['domain' => 'example.tld', 'key' => "-----BEGIN PRIVATE KEY-----\nsecret"]));
        $argv = (string)file_get_contents($dir . '/argv');
        check(!str_contains($argv, 'secret') && !str_contains($argv, 'PRIVATE'), 'the key is not on any command line');
        check(str_contains((string)file_get_contents($dir . '/stdin'), 'secret'), 'the key went on standard input');
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    },
    'a uapi that ignores its input gets the arguments as before' => static function () use ($fake, $reset): void {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        $reset();
        [$dir, $uapi] = $fake(false);
        same(['ok' => 1], $uapi->call('SSL', 'install_ssl', ['domain' => 'example.tld']));
        check(str_contains((string)file_get_contents($dir . '/argv'), 'domain=example.tld'), 'on the command line');
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
        $reset();
    },
    'a uapi that ignores its input never gets a private argument: the call is refused' => static function () use ($fake, $reset): void {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        foreach ([['SSL', 'install_ssl', ['domain' => 'example.tld', 'key' => "-----BEGIN PRIVATE KEY-----\nsecret"]], ['AutoInstallSsl', 'gateway', ['payload' => '{"token":"secret"}']], ['Some', 'new_call', ['hmac_value' => 'secret']]] as [$module, $function, $arguments]) {
            $reset();
            [$dir, $uapi] = $fake(false);
            $e = throws(\SslPlugin\Cpanel\UapiException::class, static fn () => $uapi->call($module, $function, $arguments));
            check(str_contains($e->getMessage(), 'update cPanel'), 'says what to do');
            check(!str_contains((string)file_get_contents($dir . '/argv'), 'secret'), 'nothing private on any command line');
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
        $reset();
    },
];
