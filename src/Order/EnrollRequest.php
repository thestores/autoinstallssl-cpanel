<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\I18n\Lang;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\KeyTypes;
use SslPlugin\Panel\Names;

/**
 * What the customer chose on the configure step, checked and ready to send.
 */
final class EnrollRequest
{
    /** the plugin picks: a file on the website, or a DNS record for a wildcard name */
    public const PROOF_AUTO = 'auto';
    public const PROOF_FILE = 'http';
    public const PROOF_DNS  = 'dns';
    public const PROOFS     = [self::PROOF_AUTO, self::PROOF_FILE, self::PROOF_DNS];

    /**
     * @param string[] $extraNames
     * @param array{first_name:string,last_name:string,email:string,phone:string} $contact
     */
    private function __construct(
        public readonly string $commonName,
        public readonly array $extraNames,
        public readonly string $keyType,
        public readonly string $proof,
        public readonly array $contact,
        /** @var string[] names no validation file can be served for (the panel says so): always a DNS record */
        private readonly array $dnsOnly = [],
        /**
         * The organisation an OV / EV certificate is issued to, in the Gateway's shape {name, address_line_1,
         * address_line_2, city, region, country, postal_code, phone}; null for domain-validated orders.
         * @var array<string,string>|null
         */
        public readonly ?array $organization = null,
    ) {
    }

    /**
     * @param array<string,mixed> $form the posted fields
     * @param array<string,int>|null $san extra names the order includes {single, wildcard}; null = not known, not checked
     * @param array<string,mixed>|null $product the product's rules (Snapshot::$product); null = not known, not checked
     * @throws EnrollInputException with a message per wrong field
     */
    public static function fromForm(array $form, Domains $domains, ?array $san = null, ?array $product = null): self
    {
        $text   = static fn (string $key): string => is_string($form[$key] ?? null) ? trim($form[$key]) : '';
        $errors = [];

        // the main name: one of the account's domains, optionally as a wildcard
        $domain   = strtolower($text('domain'));
        $rule     = (string)($product['wildcard'] ?? '');
        $wildcard = $rule === 'only' || ($text('wildcard') === '1' && $rule !== 'no');
        $common   = '';
        if ($domain === '' || !in_array($domain, $domains->names(), true)) {
            $errors['domain'] = Lang::t('Please choose one of your domains.');
        } else {
            $common = ($wildcard ? '*.' : '') . $domain;
        }

        // Single-name products include the "www." name on their own, and sending it as an extra name makes the
        // certificate authority refuse the whole order (seen on the sandbox, 2026-12-05). Multi-name products do
        // not add it (seen 2026-12-09: the certificate named only the domain), so there the form offers it as one
        // of the extra names ("www" ticked).
        $more = (array)($form['more'] ?? []);
        if ($text('www') === '1' && $common !== '' && !$wildcard && !str_starts_with($domain, 'www.') && (int)($san['single'] ?? 0) > 0) {
            array_unshift($more, 'www.' . $domain);
        }
        $extra = [];
        try {
            $extra = self::pickExtras($more, $common, static fn (string $n): bool => $domains->owner($n) !== null, $san);
        } catch (EnrollInputException $e) {
            $errors += $e->errors;
        }

        $keyType = $text('key_type') !== '' ? $text('key_type') : KeyTypes::DEFAULT;
        if (!in_array($keyType, KeyTypes::ALL, true)) {
            $errors['key_type'] = Lang::t('Please choose a key type from the list.');
        }

        $proof = $text('proof') !== '' ? $text('proof') : self::PROOF_AUTO;
        if (!in_array($proof, self::PROOFS, true)) {
            $errors['proof'] = Lang::t('Please choose how to prove ownership.');
        } elseif ($proof === self::PROOF_FILE && $wildcard) {
            $errors['proof'] = Lang::t('A wildcard certificate can only be proven with a DNS record.');
        }

        $contact = [
            'first_name' => mb_substr($text('first_name'), 0, 60),
            'last_name'  => mb_substr($text('last_name'), 0, 60),
            'email'      => $text('email'),
            'phone'      => (string)preg_replace('/[^0-9+]/', '', $text('phone')),
        ];
        if (mb_strlen($contact['first_name']) < 2) {
            $errors['first_name'] = Lang::t('Please enter your first name.');
        }
        if (mb_strlen($contact['last_name']) < 2) {
            $errors['last_name'] = Lang::t('Please enter your last name.');
        }
        if (strlen($contact['email']) > 200 || filter_var($contact['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = Lang::t('Please enter a valid e-mail address.');
        }
        if (!preg_match('/^\+?[0-9]{6,15}$/', $contact['phone'])) {
            $errors['phone'] = Lang::t('Please enter a phone number with the country code, for example +37120000000.');
        }

        // OV / EV: the certificate authority checks the organisation, so it must be the real one
        $organization = null;
        if (in_array($product['validation'] ?? '', ['OV', 'EV'], true)) {
            [$organization, $orgErrors] = self::organization($text, $contact['phone']);
            $errors += $orgErrors;
        }

        if ($errors !== []) {
            throw new EnrollInputException($errors);
        }

        $dnsOnly = self::dnsOnly($domains, $extra);

        return new self($common, $extra, $keyType, $proof, $contact, $dnsOnly, $organization);
    }

    /**
     * Those of the names that can only be proven with a DNS record (names without a website, such as mail names).
     * A panel that has no such names has no such method.
     *
     * @param string[] $names
     * @return string[]
     */
    public static function dnsOnly(Domains $domains, array $names): array
    {
        return method_exists($domains, 'provenByDnsOnly') ? array_values(array_filter($names, static fn (string $n): bool => $domains->provenByDnsOnly($n))) : [];
    }

    /** The organisation fields of the form, as the posted field => the Gateway's field. */
    public const ORG_FIELDS = [
        'org_name' => 'name', 'org_address' => 'address_line_1', 'org_address2' => 'address_line_2', 'org_city' => 'city',
        'org_region' => 'region', 'org_country' => 'country', 'org_postal' => 'postal_code', 'org_phone' => 'phone',
    ];

    /**
     * The organisation of an OV / EV order, checked.
     *
     * @param \Closure(string):string $text reads a posted field
     * @return array{0:array<string,string>,1:array<string,string>} the organisation and the errors per field
     */
    private static function organization(\Closure $text, string $contactPhone): array
    {
        $clean  = static fn (string $v, int $max): string => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v))), 0, $max);
        $org    = [];
        $errors = [];
        foreach (self::ORG_FIELDS as $field => $key) {
            $org[$key] = $clean($text($field), $key === 'name' ? 64 : 100);
        }
        $org['country'] = strtoupper($org['country']);
        $org['phone']   = (string)preg_replace('/[^0-9+]/', '', $org['phone']);
        if ($org['phone'] === '') {
            $org['phone'] = $contactPhone;
        }
        $need = [
            'org_name'    => [$org['name'], Lang::t('Please enter the legal name of the organisation.')],
            'org_address' => [$org['address_line_1'], Lang::t('Please enter the street address of the organisation.')],
            'org_city'    => [$org['city'], Lang::t('Please enter the city.')],
            'org_region'  => [$org['region'], Lang::t('Please enter the state, province or region.')],
            'org_postal'  => [$org['postal_code'], Lang::t('Please enter the postal code.')],
        ];
        foreach ($need as $field => [$value, $message]) {
            if (mb_strlen($value) < 2) {
                $errors[$field] = $message;
            }
        }
        if (!preg_match('/^[A-Z]{2}$/', $org['country'])) {
            $errors['org_country'] = Lang::t('Please enter the two-letter country code, for example DE.');
        }
        if (!preg_match('/^\+?[0-9]{6,15}$/', $org['phone'])) {
            $errors['org_phone'] = Lang::t('Please enter a phone number with the country code, for example +37120000000.');
        }

        return [$org, $errors];
    }

    /** @return array<string,string> the organisation as subject fields of the certificate request, [] for DV */
    public function csrSubject(): array
    {
        return self::subjectOf($this->organization);
    }

    /**
     * @param array<string,mixed>|null $organization in the Gateway's shape
     * @return array<string,string> the subject fields of a certificate request
     */
    public static function subjectOf(?array $organization): array
    {
        if ($organization === null || !is_string($organization['name'] ?? null) || $organization['name'] === '') {
            return [];
        }

        return array_filter([
            'countryName'         => (string)($organization['country'] ?? ''),
            'stateOrProvinceName' => (string)($organization['region'] ?? ''),
            'localityName'        => (string)($organization['city'] ?? ''),
            'organizationName'    => (string)$organization['name'],
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * The extra names ticked on a form: cleaned, without the main name, each one allowed, within the order's limits.
     *
     * @param array<int|string,mixed> $raw the posted list
     * @param \Closure(string):bool $allowed may this name be on the certificate
     * @param array<string,int>|null $san extra names the order includes; null = not known, not checked
     * @return string[]
     * @throws EnrollInputException with the message on the field "more"
     */
    public static function pickExtras(array $raw, string $common, \Closure $allowed, ?array $san): array
    {
        $extra = [];
        foreach ($raw as $name) {
            $name = is_string($name) ? strtolower(trim($name)) : '';
            if ($name === '' || $name === $common) {
                continue;
            }
            if (!$allowed($name)) {
                throw new EnrollInputException(['more' => Lang::t('One of the extra names is not a domain of this account.')]);
            }
            $extra[] = $name;
        }
        try {
            $extra = $extra === [] ? [] : array_values(array_diff(Names::clean($extra), [$common]));
        } catch (\InvalidArgumentException $e) {
            throw new EnrollInputException(['more' => $e->getMessage()]);
        }
        if ($san !== null) {
            $problem = self::overLimit($extra, $san);
            if ($problem !== '') {
                throw new EnrollInputException(['more' => $problem]);
            }
        }

        return $extra;
    }

    /**
     * A request that only names the certificate, for the checks before a replacement with other names: the plugin
     * picks the proof, nothing else is set.
     *
     * @param string[] $extra
     * @param string[] $dnsOnly
     */
    public static function forNames(string $common, array $extra, array $dnsOnly = []): self
    {
        return new self($common, array_values($extra), KeyTypes::DEFAULT, self::PROOF_AUTO, ['first_name' => '', 'last_name' => '', 'email' => '', 'phone' => ''], array_values($dnsOnly));
    }

    /**
     * Why these extra names do not fit the order, '' when they do. Checked here so the customer gets a clear answer
     * on the form instead of the certificate authority refusing the whole order.
     *
     * @param string[] $extra
     * @param array<string,int> $san
     */
    public static function overLimit(array $extra, array $san): string
    {
        $single   = (int)($san['single'] ?? 0);
        $wildcard = (int)($san['wildcard'] ?? 0);
        $wild     = count(array_filter($extra, static fn (string $n): bool => str_starts_with($n, '*.')));
        $plain    = count($extra) - $wild;
        if ($single === 0 && $wildcard === 0 && $extra !== []) {
            return Lang::t('Your certificate protects one domain (its www. address is included). Extra names are not part of this order.');
        }
        if ($plain > $single) {
            return $single === 1 ? Lang::t('Your certificate includes 1 extra name. Please choose no more than 1.') : Lang::t('Your certificate includes {n} extra names. Please choose no more than {n}.', ['n' => $single]);
        }
        if ($wild > $wildcard) {
            return $wildcard === 1 ? Lang::t('Your certificate includes 1 extra wildcard name.') : Lang::t('Your certificate includes {n} extra wildcard names.', ['n' => $wildcard]);
        }

        return '';
    }


    /** @return string[] the main name first */
    public function names(): array
    {
        return array_merge([$this->commonName], $this->extraNames);
    }

    /** @return array<string,mixed> what was chosen, kept with the certificate to fill in the form of its renewal */
    public function choices(): array
    {
        $wildcard = str_starts_with($this->commonName, '*.');

        return [
            'domain'   => $wildcard ? substr($this->commonName, 2) : $this->commonName,
            'wildcard' => $wildcard,
            'more'     => $this->extraNames,
            'key_type' => $this->keyType,
            'proof'    => $this->proof,
            'contact'  => $this->contact,
        ] + ($this->organization !== null ? ['organization' => $this->organization] : []);
    }

    /**
     * The same request with these names proven by a DNS record. Only when the customer left the method to the
     * plugin; a method the customer chose is never changed behind their back.
     *
     * @param string[] $names
     */
    public function withDns(array $names): self
    {
        if ($this->proof !== self::PROOF_AUTO) {
            return $this;
        }
        $known = $this->names();

        return new self($this->commonName, $this->extraNames, $this->keyType, $this->proof, $this->contact,
            array_values(array_unique(array_merge($this->dnsOnly, array_values(array_intersect($names, $known))))), $this->organization);
    }

    /** The method the Gateway is told for one name. */
    public function methodFor(string $name): string
    {
        if ($this->proof === self::PROOF_DNS || str_starts_with($name, '*.') || in_array($name, $this->dnsOnly, true)) {
            return self::PROOF_DNS;
        }

        return self::PROOF_FILE;
    }

    /** @return array<string,mixed> the body of the Gateway's "complete order" call, without the CSR */
    public function toGateway(): array
    {
        $person = $this->contact + ['title' => 'Administrator'];
        $body   = [
            'common_name' => ['name' => $this->commonName, 'validation_method' => $this->methodFor($this->commonName)],
            'contacts'    => ['administrator' => $person, 'technical' => $person],
        ];
        if ($this->organization !== null) {
            $body['contacts']['organization'] = $this->organization;
        }
        if ($this->extraNames !== []) {
            $body['alternative_names'] = array_map(fn (string $n): array => ['name' => $n, 'validation_method' => $this->methodFor($n)], $this->extraNames);
        }

        return $body;
    }
}
