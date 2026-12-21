<?php

declare(strict_types=1);

namespace SslPlugin\Acme;

/**
 * An ACME server's refusal (RFC 8555 problem document) or a failed exchange with it.
 */
final class AcmeException extends \RuntimeException
{
    /**
     * @param string   $type     the problem type without the "urn:ietf:params:acme:error:" prefix ('' = not from the server)
     * @param string[] $names    names the server named as the cause (sub-problems, or names in brackets in the text)
     */
    public function __construct(string $detail, public readonly string $type = '', public readonly int $status = 0, public readonly array $names = [])
    {
        parent::__construct($detail);
    }

    public static function fromAnswer(int $status, string $body): self
    {
        $problem = json_decode($body, true);
        if (!is_array($problem)) {
            return new self('The ACME server answered HTTP ' . $status . '.', '', $status);
        }
        $type   = preg_replace('/^urn:ietf:params:acme:error:/', '', (string)($problem['type'] ?? '')) ?? '';
        $detail = mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)($problem['detail'] ?? ''))), 0, 400);
        $names  = [];
        foreach (array_slice(is_array($problem['subproblems'] ?? null) ? $problem['subproblems'] : [], 0, 100) as $sub) {
            $value = is_array($sub) ? strtolower((string)($sub['identifier']['value'] ?? '')) : '';
            if ($value !== '') {
                $names[] = $value;
            }
        }
        // Sectigo names the refused names in the text only: "... has not been delegated [a.example, b.example]"
        if ($names === [] && preg_match('/\[([^\]]{1,4000})\]/', $detail, $m)) {
            foreach (preg_split('/[\s,]+/', strtolower($m[1])) ?: [] as $value) {
                if (preg_match('/^(\*\.)?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $value)) {
                    $names[] = $value;
                }
            }
        }

        return new self($detail !== '' ? $detail : 'The ACME server refused the request (' . ($type !== '' ? $type : 'HTTP ' . $status) . ').', $type, $status, array_values(array_unique($names)));
    }

    /**
     * The server refused names because they are not part of the subscription (as opposed to a passing problem).
     * "unauthorized" counts only when the server names the names: without them it is about the account (EAB keys
     * that ran out or were withdrawn), and leaving names out would only hide that.
     */
    public function namesNotAllowed(): bool
    {
        return $this->type === 'rejectedIdentifier' || ($this->type === 'unauthorized' && $this->names !== [])
            || ($this->type === 'malformed' && $this->names !== [] && stripos($this->getMessage(), 'identifier') !== false);
    }
}
