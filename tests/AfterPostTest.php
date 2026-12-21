<?php

declare(strict_types=1);

use SslPlugin\Web\AfterPost;

/*
 * Post/Redirect/Get: the page a form produced is kept once, for its own session, and reached by GET.
 */

$base = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-after-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return (string)realpath($dir);
};

return [
    'after post: the page is kept, read once by its own session, then gone' => static function () use ($base): void {
        $dir  = $base();
        $mine = new AfterPost($dir, '/cpsess1111111111');
        $id   = $mine->keep('<p>The approval e-mail was sent again</p>');
        check(preg_match('/^[a-f0-9]{16}$/', $id) === 1, 'an ID for the address');
        same(null, (new AfterPost($dir, '/cpsess2222222222'))->take($id), 'another session never reads it');
        same('<p>The approval e-mail was sent again</p>', $mine->take($id));
        same(null, $mine->take($id), 'read once: a reload shows the page as it is now');
        $mode = fileperms($dir . '/after-post') & 0777;
        same(0700, $mode, 'folder for the page user only');
    },
    'after post: old pages are gone, odd IDs are refused, nothing is kept without a session or a folder' => static function () use ($base): void {
        $dir   = $base();
        $after = new AfterPost($dir, '/cpsess1111111111');
        $id    = $after->keep('old');
        foreach (glob($dir . '/after-post/*.html') ?: [] as $file) {
            touch($file, time() - AfterPost::TTL - 5);
        }
        same(null, $after->take($id), 'too old');
        same(null, $after->take('../../etc/passwd'));
        same(null, $after->take(['x']));
        same('', (new AfterPost($dir, ''))->keep('x'), 'no session: shown directly');
        same('', (new AfterPost($dir . '/missing', '/cpsess1'))->keep('x'), 'the folder is never created');
        $other = $base();
        symlink($other, $other . '-link');
        same('', (new AfterPost($other . '-link', '/cpsess1'))->keep('x'), 'a linked folder is not used');
    },
    'after post: the address is the same page by GET, with the kept page\'s ID' => static function (): void {
        same('index.live.php?page=view&id=abc123&shown=0123456789abcdef', AfterPost::url('index.live.php', ['page' => 'view', 'id' => 'abc123', 'shown' => 'old'], '0123456789abcdef'));
        same('index.php?shown=0123456789abcdef', AfterPost::url('index.php', ['x' => ['nested']], '0123456789abcdef'));
    },
    'pages: both entry pages redirect after a form, before anything is printed' => static function (): void {
        foreach (['pages/cpanel/index.live.php' => 'CpanelApp::SELF', 'pages/whm/index.php' => 'WhmApp::SELF'] as $page => $self) {
            $code = (string)file_get_contents(dirname(__DIR__) . '/' . $page);
            check(str_contains($code, "AfterPost::url($self, \$query, \$id), true, 303"), $page . ': 303 to the page by GET');
            check(strpos($code, '303') < strpos($code, 'SecurityHeaders::send()'), $page . ': before the page is printed');
        }
    },
];
