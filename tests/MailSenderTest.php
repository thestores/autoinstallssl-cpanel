<?php

declare(strict_types=1);

use SslPlugin\Alert\SendmailMailer;

/*
 * The sender of an alert mail: the user the job runs as, or an address the panel gives.
 */

/** a stand-in for sendmail that writes down how it was called and what it was given */
$fake = static function (): array {
    // not the temp folder: servers often forbid running programs from there
    $home = (string)getenv('HOME');
    $dir  = (is_dir($home) && is_writable($home) ? $home : sys_get_temp_dir()) . '/sslplugin-mail-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $bin = $dir . '/sendmail';
    file_put_contents($bin, "#!/bin/sh\necho \"\$@\" > '$dir/args'\ncat > '$dir/message'\n");
    chmod($bin, 0700);

    return [$bin, $dir];
};
$clean = static function (string $dir): void {
    array_map('unlink', (array)glob($dir . '/*'));
    rmdir($dir);
};

return [
    'mail: a long subject in another script goes in encoded words of at most 75 characters' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        $subject = 'Сертификат для вашего сайта будет выпущен после подтверждения владения доменом';
        same(true, (new SendmailMailer('Hosting Co', $bin))->send('a@b.tld', $subject, 'Body'));
        $message = (string)file_get_contents($dir . '/message');
        preg_match('/^Subject: (.*?)\n(?! )/ms', $message, $m);
        $words = preg_split('/\n /', $m[1] ?? '');
        check(count($words) > 1, 'folded');
        $back = '';
        foreach ($words as $word) {
            check(strlen($word) <= 75 && preg_match('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=$/', $word) === 1, 'one encoded word per line, at most 75 characters');
            $back .= base64_decode(substr($word, 10, -2));
        }
        same($subject, $back, 'every character kept, none cut in half');
        $clean($dir);
    },
    'mail: an address of its own is the sender and takes the bounces' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin, 'support@host.tld'))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i -f support@host.tld', trim((string)file_get_contents($dir . '/args')));
        same(true, str_contains((string)file_get_contents($dir . '/message'), '<support@host.tld>'));
        $clean($dir);
    },
    'mail: without one the job\'s own user is the sender, as before' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i', trim((string)file_get_contents($dir . '/args')));
        $clean($dir);
    },
    'mail: an address that is not one is ignored' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin, "x@y.tld\nBcc: z@y.tld"))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i', trim((string)file_get_contents($dir . '/args')));
        same(false, str_contains((string)file_get_contents($dir . '/message'), 'z@y.tld'));
        $clean($dir);
    },
    'mail: a designed mail carries the plain text, the HTML and the logo beside it' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        $png         = "\x89PNG\r\n\x1a\n" . str_repeat('x', 40);
        same(true, (new SendmailMailer('Hosting Co', $bin))->sendHtml('a@b.tld', 'Subject', "Plain words", '<p>Rich words</p>', [], ['logo@x' => ['type' => 'image/png', 'bytes' => $png]]));
        $message = (string)file_get_contents($dir . '/message');
        check((bool)preg_match('/^Content-Type: multipart\/related; boundary="(rel-[0-9a-f]+)"$/m', $message, $rel), 'related wraps the whole mail');
        check((bool)preg_match('/^Content-Type: multipart\/alternative; boundary="(alt-[0-9a-f]+)"$/m', $message, $alt), 'text and HTML are alternatives');
        same(1, substr_count($message, '--' . $rel[1] . '--'));
        same(1, substr_count($message, '--' . $alt[1] . '--'));
        check(str_contains($message, "Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n\nPlain words\n"), 'the plain text is readable as it is');
        check(str_contains($message, base64_encode('<p>Rich words</p>')), 'the HTML is base64, so no line is ever too long');
        check(str_contains($message, "Content-ID: <logo@x>") && str_contains($message, chunk_split(base64_encode($png), 76, "\n")), 'the logo is inside');
        check(strpos($message, 'text/plain') < strpos($message, 'text/html'), 'plain text first, the preferred HTML last');
        $clean($dir);
    },
    'mail: without pictures only the two texts, and a picture of another kind is left out' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('', $bin))->sendHtml('a@b.tld', 'S', 'T', '<b>H</b>', [], ['bad id>' => ['type' => 'image/png', 'bytes' => 'x'], 'svg@x' => ['type' => 'image/svg+xml', 'bytes' => '<svg/>']]));
        $message = (string)file_get_contents($dir . '/message');
        check(str_contains($message, 'Content-Type: multipart/alternative;') && !str_contains($message, 'multipart/related') && !str_contains($message, 'Content-ID'), 'no pictures');
        $clean($dir);
    },
];
