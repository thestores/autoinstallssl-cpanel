<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/** The relay used in the same process: when the caller already is root (command line run by root, tests) */
final class RelayBroker implements Broker
{
    public function __construct(private readonly Relay $relay, private readonly string $account = '')
    {
    }

    public function send(string $method, Token $token, string $suffix, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $answer = $this->relay->handle($this->account, (string)json_encode(
            ['method' => $method, 'token' => $token->value(), 'suffix' => $suffix, 'headers' => array_values($headers), 'body' => $body, 'timeout' => $timeout],
            JSON_UNESCAPED_SLASHES
        ));

        return Relay::decodeAnswer((string)json_encode($answer), $method !== 'GET');
    }

    /** The broker for this process: root runs the relay itself, an account goes through cPanel's admin binary */
    public static function forProcess(\SslPlugin\Cpanel\Uapi $uapi): Broker
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return new self(new Relay(new CurlTransport(), \SslPlugin\Config::load()->environment(), Credentials::load()));
        }

        return new UapiBroker($uapi);
    }
}
