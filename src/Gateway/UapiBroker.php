<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

use SslPlugin\Cpanel\Uapi;
use SslPlugin\Cpanel\UapiException;

/**
 * The account side of the relay: UAPI AutoInstallSsl::gateway (packaging/cpanel/AutoInstallSsl.pm) hands the request to the
 * root admin binary, which runs bin/relay.php with the account name cPanel reports for the caller.
 */
final class UapiBroker implements Broker
{
    public function __construct(private readonly Uapi $uapi)
    {
    }

    public function send(string $method, Token $token, string $suffix, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $payload = json_encode([
            'method'  => $method,
            'token'   => $token->value(),
            'suffix'  => $suffix,
            'headers' => array_values($headers),
            'body'    => $body,
            'timeout' => $timeout,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $write = $method !== 'GET';

        try {
            $answer = $this->uapi->call('AutoInstallSsl', 'gateway', ['payload' => $payload]);
        } catch (UapiException $e) {
            // the relay may have sent an order request before failing: a write is reported as possibly carried out
            throw new TransportException('relay: ' . $e->getMessage(), $write);
        }

        return Relay::decodeAnswer(is_string($answer) ? $answer : '', $write);
    }
}
