<?php

declare(strict_types=1);

namespace SslPlugin\Web;

/**
 * Headers for the plugin's HTML pages: no framing by other sites, no plugins or base address, forms only to this
 * server, and no page address sent to other sites. Scripts are not limited: the panel's own frame around the page
 * uses inline scripts. cPanel and WHM already send X-Frame-Options, X-Content-Type-Options and a no-store
 * Cache-Control with every page (checked on cPanel 138), so they are not sent twice.
 */
final class SecurityHeaders
{
    public const POLICY = "frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'";

    /** @return array<string,string> */
    public static function all(): array
    {
        return [
            'Content-Security-Policy' => self::POLICY,
            'Referrer-Policy'         => 'same-origin',
        ];
    }

    public static function send(): void
    {
        if (headers_sent()) {
            return;
        }
        foreach (self::all() as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
