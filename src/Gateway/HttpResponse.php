<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

final class HttpResponse
{
    /** @param array<string,string> $headers answer headers, names in lower case (last one wins) */
    public function __construct(public readonly int $status, public readonly string $body, public readonly array $headers = [])
    {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }
}
