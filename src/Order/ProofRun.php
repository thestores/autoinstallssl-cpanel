<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Store\Record;

/**
 * What one run of the Prover works with: the record as it was read, and the parts of it the run changes. Only what
 * differs in the end is written back, name by name (Prover::save()).
 */
final class ProofRun
{
    /** @var array<string,mixed> the proofs in place, by name */
    public array $proofs;
    /** @var array<string,mixed> since when each name has been waiting for a file or a DNS proof */
    public array $waits;
    /** @var array<string,mixed> names changed to an approval e-mail by the plugin */
    public array $mailed;
    /**
     * Names the authority already said were proven (Sectigo OV / EV: the domain is done, the organisation not yet,
     * while the order answer still shows the name open): asking again only brings the same refusal.
     *
     * @var array<string,mixed>
     */
    public array $confirmed;
    /** when the authority was last asked to check */
    public int $recheckedAt;
    public readonly int $now;
    /** a proof was placed for the first time, or a new one took the place of an old one */
    public bool $fresh = false;
    /** something was asked for that the order shows only when it is read again */
    public bool $reread = false;
    /** @var array<string,?bool> DNS records looked up in this run: seen or not, null = could not be told */
    public array $looked = [];

    public function __construct(
        public readonly Record $before,
        /** the customer (or the job) wants the authority to check */
        public readonly bool $ask,
        /** the background job, not a page */
        public readonly bool $job,
    ) {
        $this->proofs      = $before->proofs ?? [];
        $this->waits       = $before->waits ?? [];
        $this->mailed      = $before->mailed ?? [];
        $this->confirmed   = $before->confirmed ?? [];
        $this->recheckedAt = $before->recheckedAt;
        $this->now         = time();
    }

    public function changed(): bool
    {
        return $this->fresh || $this->recheckedAt !== $this->before->recheckedAt
            || ($this->before->confirmed ?? []) !== $this->confirmed || ($this->before->proofs ?? []) !== $this->proofs
            || ($this->before->waits ?? []) !== $this->waits || ($this->before->mailed ?? []) !== $this->mailed;
    }
}
