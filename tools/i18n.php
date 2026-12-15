<?php

declare(strict_types=1);

/**
 * i18n.php [code]  - the texts of the cPanel pages and how a language file covers them (CP-24).
 *   no code: every key, one per line as JSON
 *   code:    keys missing from locales/<code>.php and entries no longer used, as JSON
 */
require dirname(__DIR__) . '/src/Autoload.php';

use SslPlugin\I18n\Keys;

$root = dirname(__DIR__);
$keys = array_keys(Keys::find($root));
$code = $argv[1] ?? '';
if ($code === '') {
    foreach ($keys as $key) {
        echo json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    }
    exit(0);
}
if (!preg_match('/^[a-z]{2,3}$/', $code)) {
    fwrite(STDERR, "language code expected\n");
    exit(2);
}
$file  = $root . '/locales/' . $code . '.php';
$texts = is_file($file) ? require $file : [];
echo json_encode([
    'missing' => array_values(array_diff($keys, array_keys($texts))),
    'unused'  => array_values(array_diff(array_keys($texts), $keys)),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
