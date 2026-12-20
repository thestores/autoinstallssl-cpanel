<?php

declare(strict_types=1);

namespace SslPlugin\Branding;

/**
 * The product's own name and logo: AutoInstall SSL, on every panel.
 *
 * The name is a brand and is never translated. The logo files are the product's own drawings (assets/brand), put
 * into the page as they are, so they take the colour of the text around them.
 */
final class Product
{
    public const NAME = 'AutoInstall SSL';
    public const ID   = 'autoinstallssl';
    public const URL  = 'https://autoinstallssl.com/';

    private const FILES = ['' => 'autoinstall-ssl', 'mark' => 'autoinstall-ssl-mark', 'cpanel' => 'autoinstall-ssl-cpanel', 'plesk' => 'autoinstall-ssl-plesk', 'directadmin' => 'autoinstall-ssl-directadmin'];

    /** The name with the panel it runs in: "AutoInstall SSL for cPanel" */
    public static function nameFor(string $panel): string
    {
        return $panel === '' ? self::NAME : self::NAME . ' for ' . $panel;
    }

    /**
     * The logo as SVG markup for the page, '' when the file is not there.
     *
     * @param string $assets  the folder of the pages' assets (the one that holds brand/)
     * @param string $variant '' (name only), 'mark' (the sign alone), 'cpanel', 'plesk' or 'directadmin'
     */
    public static function logo(string $assets, string $variant = ''): string
    {
        $file = rtrim($assets, '/\\') . '/brand/' . (self::FILES[strtolower($variant)] ?? self::FILES['']) . '.svg';
        $svg  = is_file($file) ? (string)@file_get_contents($file) : '';

        return str_starts_with($svg, '<svg ') ? $svg : '';
    }

    /** The block shown above the pages when the hosting provider has set no name and no logo of its own */
    public static function banner(string $assets, string $variant = ''): string
    {
        $logo = self::logo($assets, $variant);

        return $logo === '' ? '' : '<div class="sp-brand sp-brand--product">' . $logo . '</div>';
    }
}
