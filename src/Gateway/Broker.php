<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/**
 * Carries a Gateway call for a TSS token to root, where the hosting provider's API credentials are
 * (see Relay). The account side never sees the credentials and cannot choose which order is called.
 */
interface Broker
{
    /**
     * @param string   $suffix  '' or one of the order's sub-paths (/files, /validation/change ...)
     * @param string[] $headers the "Name: value" lines the request would carry
     * @throws TransportException when no answer came back; ->sent says whether the request may have been carried out
     */
    public function send(string $method, Token $token, string $suffix, array $headers, ?string $body, int $timeout): HttpResponse;
}
