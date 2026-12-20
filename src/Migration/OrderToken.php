<?php

declare(strict_types=1);

namespace SslPlugin\Migration;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\CertBundle;
use SslPlugin\Version;

/**
 * The token of an order the earlier version, AutoInstall SSL 3.x, kept no token for, read as root by the order's
 * number with the reseller API credentials (only an order of that reseller account answers).
 *
 * The 3.x order list lives in the customer's home and the customer can write any order number into it, so a token
 * is only handed over when the customer's own website on this server serves the order's current certificate, which
 * cPanel installs only together with its private key: the customer has the certificate already. Root checks that
 * here, before the token ever reaches a process of the account.
 */
final class OrderToken
{
    /** @var \Closure(string):string fingerprint of the certificate this server serves for a host name, '' for none */
    private readonly \Closure $served;

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly Environment $environment,
        private readonly ?string $header,
        ?\Closure $served = null,
    ) {
        $this->served = $served ?? self::servedHere(...);
    }

    /**
     * The token, or why it is not given.
     *
     * @param string $domain the website the 3.x row names (without www.), checked to belong to the account already
     */
    public function verified(string $order, string $domain): Token|string
    {
        if (preg_match('/^[0-9]{1,15}$/', $order) !== 1) {
            return 'The earlier version has neither a token nor a usable order number for this order. The customer adds the token on the AutoInstall SSL page.';
        }
        if ($this->header === null) {
            return 'The earlier version kept no token for this order, and no reseller API credentials are saved to read it with. Save them on the Settings page first.';
        }
        try {
            $item = $this->get($order, '');
            if ($item === null) {
                return 'Order ' . $order . ' could not be read with your reseller API credentials (it may belong to another reseller account). The customer adds the token on the AutoInstall SSL page.';
            }
            $item  = is_array($item['items'][0] ?? null) ? $item['items'][0] : $item;
            $token = (string)($item['id'] ?? '') === $order ? self::token((string)($item['token'] ?? '')) : null;
            if ($token === null) {
                return 'The certificate service gave no token for order ' . $order . '. The customer adds the token on the AutoInstall SSL page.';
            }
            $files = $this->get($order, '/files');
        } catch (TransportException $e) {
            return 'The certificate service did not answer when the token of this order was read. Please try again later.';
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $theirs = array_values(array_filter(array_map(
            static fn (string $pem): string => CertBundle::fingerprintOf($pem),
            CertBundle::certificates((array)($files['files'] ?? [])),
        )));
        if ($theirs === []) {
            return 'This order has no issued certificate (it still waits for one, or it has ended), so it cannot be told whose it is. The customer adds the token on the AutoInstall SSL page.';
        }
        foreach ([$domain, 'www.' . $domain] as $host) {
            if (in_array(($this->served)($host), $theirs, true)) {
                return $token;
            }
        }

        return 'The website does not use the certificate of this order, so the token was not read for it. If the order should protect the website, the customer adds its token on the AutoInstall SSL page.';
    }

    /** @return array<string,mixed>|null null when the order is not one of this reseller account */
    private function get(string $order, string $suffix): ?array
    {
        $answer = $this->transport->send(
            'GET',
            $this->environment->baseFor(Token::VENDOR_TSS) . '/certificates/tls/' . $order . $suffix,
            ['Accept: application/json', 'Authorization: ' . $this->header, 'User-Agent: cpanel-plugin/' . Version::current()],
            null,
            Client::READ_TIMEOUT,
        );
        if ($answer->status === 401) {
            throw new \RuntimeException('The saved reseller API credentials were not accepted. Check them on the Settings page.');
        }
        $data = $answer->status === 200 ? json_decode($answer->body, true) : null;

        return is_array($data) ? $data : null;
    }

    private static function token(string $value): ?Token
    {
        try {
            $token = Token::parse($value);
        } catch (InvalidTokenException $e) {
            return null;
        }

        return $token->vendor() === Token::VENDOR_TSS ? $token : null;
    }

    /**
     * The certificate the web server here serves for a host name, asked at the address its SSL site listens on
     * (cPanel's /etc/userdatadomains: Apache answers 127.0.0.1 with the server's own certificate only)
     */
    public static function servedHere(string $host, string $address = '127.0.0.1:443'): string
    {
        if (preg_match('/^[a-z0-9.-]{1,253}$/', $host) !== 1 || preg_match('/^(\[[0-9a-f:]+\]|[0-9.]+):[0-9]{1,5}$/i', $address) !== 1) {
            return '';
        }
        $context = stream_context_create(['ssl' => [
            'peer_name'         => $host,
            'SNI_enabled'       => true,
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'capture_peer_cert' => true,
        ]]);
        $socket = @stream_socket_client('ssl://' . $address, $errno, $error, 10, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return '';
        }
        $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        if ($cert === null || !openssl_x509_export($cert, $pem)) {
            return '';
        }

        return CertBundle::fingerprintOf($pem);
    }
}
