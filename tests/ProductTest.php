<?php

declare(strict_types=1);

use SslPlugin\Branding\Product;

$assets = dirname(__DIR__) . '/pages/cpanel/assets';

return [
    'product: the name, with and without the panel' => static function (): void {
        check(Product::NAME === 'AutoInstall SSL', 'name');
        check(Product::nameFor('Plesk') === 'AutoInstall SSL for Plesk', 'name for a panel');
        check(Product::nameFor('') === 'AutoInstall SSL', 'no panel');
    },
    'product: every logo is SVG without script and takes the text colour' => static function () use ($assets): void {
        foreach (['', 'mark', 'cpanel', 'plesk', 'directadmin', 'CPANEL'] as $variant) {
            $svg = Product::logo($assets, $variant);
            check(str_starts_with($svg, '<svg '), 'svg: ' . $variant);
            check(!preg_match('/<script|\son[a-z]+=|href=|<foreignObject|<image/i', $svg), 'nothing but drawing: ' . $variant);
            check(str_contains($svg, 'currentColor') && !preg_match('/#[0-9a-f]{6}/i', $svg), 'text colour: ' . $variant);
        }
        check(str_contains(Product::logo($assets, 'directadmin'), 'AutoInstall SSL for DirectAdmin'), 'panel variant');
        check(Product::logo($assets, 'unknown') === Product::logo($assets), 'unknown variant gives the plain logo');
    },
    'product: no logo file, no banner' => static function () use ($assets): void {
        check(Product::logo('/nonexistent') === '' && Product::banner('/nonexistent') === '', 'missing file');
        check(str_starts_with(Product::banner($assets, 'mark'), '<div class="sp-brand sp-brand--product"><svg '), 'banner');
    },
];
