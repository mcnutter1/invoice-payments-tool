<?php

namespace App\Services\Insurance;

use App\Exceptions\DomainException;
use App\Models\Business;
use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\PrivateDocument;
use App\Models\PublicToken;
use App\Services\Audit;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\PdfRenderer;
use App\Services\Notifications\EmailComposer;
use App\Services\PublicAccess\PublicLinkService;
use App\Support\Context;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The business's own certificate of insurance (evidence of coverage): settings, issuing numbered,
 * signed and dated certificates, delivering them through expiring links, and public verification.
 */
class InsuranceService
{
    public const COVERAGE_TYPES = [
        'professional' => 'Professional Liability (Errors & Omissions)',
        'cyber' => 'Cyber Liability',
        'general' => 'Commercial General Liability',
        'auto' => 'Commercial Automobile Liability',
        'umbrella' => 'Umbrella / Excess Liability',
        'workers_comp' => 'Workers’ Compensation & Employers’ Liability',
        'property' => 'Commercial Property',
        'other' => 'Other coverage',
    ];

    public const BASES = ['claims_made' => 'Claims-made', 'occurrence' => 'Occurrence', '' => '—'];

    public const DEFAULT_CANCELLATION = 'Should any of the policies described above be cancelled before their expiration date, notice will be delivered in accordance with the policy provisions.';

    public function __construct(
        private readonly PdfRenderer $pdf,
        private readonly PublicLinkService $links,
        private readonly EmailComposer $email,
        private readonly DocumentStore $docs,
        private readonly Context $ctx,
    ) {}

    public function settings(Business $b): array
    {
        $s = array_merge([
            'insured_name' => $b->legal_name ?: $b->name(),
            'insured_address' => implode("\n", $b->addressLines()),
            'producer_name' => '', 'producer_address' => '', 'producer_phone' => '', 'producer_email' => '', 'producer_contact' => '',
            'policies' => [],
            'description' => '',
            'cancellation' => self::DEFAULT_CANCELLATION,
            'signer_name' => '', 'signer_title' => '', 'signer_membership_id' => null,
            'link_ttl_days' => 30, 'max_downloads' => 10, 'allow_client_requests' => true,
        ], (array) ($b->insurance_settings ?? []));
        $s['policies'] = array_values(array_map([$this, 'normalizePolicy'], (array) $s['policies']));

        return $s;
    }

    public function normalizePolicy(array $p): array
    {
        $type = isset(self::COVERAGE_TYPES[$p['type'] ?? '']) ? $p['type'] : 'other';
        $limits = [];
        foreach ((array) ($p['limits'] ?? []) as $l) {
            $label = trim((string) ($l['label'] ?? ''));
            $amount = is_numeric($l['amount'] ?? null) ? (int) $l['amount'] : null;
            if ($label !== '' || $amount) $limits[] = ['label' => $label, 'amount' => $amount];
        }

        return [
            'type' => $type,
            'label' => trim((string) ($p['label'] ?? '')) ?: self::COVERAGE_TYPES[$type],
            'insurer' => trim((string) ($p['insurer'] ?? '')), 'naic' => trim((string) ($p['naic'] ?? '')),
            'policy_number' => trim((string) ($p['policy_number'] ?? '')),
            'basis' => array_key_exists((string) ($p['basis'] ?? ''), self::BASES) ? (string) ($p['basis'] ?? '') : '',
            'effective' => $p['effective'] ?? null, 'expiration' => $p['expiration'] ?? null,
            'limits' => $limits, 'notes' => trim((string) ($p['notes'] ?? '')),
        ];
    }

    /** Policies in force on $date (effective ≤ date < expiration). */
    public function currentPolicies(Business $b, ?Carbon $date = null): array
    {
        $day = ($date ?? $b->localToday())->toDateString();

        return array_values(array_filter($this->settings($b)['policies'], fn ($p) => $p['effective'] && $p['expiration']
            && $p['effective'] <= $day && $p['expiration'] > $day && $p['insurer'] !== '' && $p['policy_number'] !== ''));
    }

    /** @return list<string> what still has to be filled in before a certificate can be issued */
    public function missing(Business $b): array
    {
        $s = $this->settings($b);

        return array_values(array_filter([
            trim((string) $s['insured_name']) === '' ? 'Insured name' : null,
            trim((string) $s['producer_name']) === '' ? 'Insurance agency / producer' : null,
            ! $s['policies'] ? 'At least one policy' : (! $this->currentPolicies($b) ? 'A policy that is currently in force (check the effective and expiration dates)' : null),
            trim((string) $s['signer_name']) === '' ? 'Authorized representative' : null,
        ]));
    }

    public function ready(Business $b): bool
    {
        return ! $this->missing($b);
    }

    /** Policies in force that expire within $days. */
    public function expiringSoon(Business $b, int $days = 30): array
    {
        $limit = $b->localToday()->addDays($days)->toDateString();

        return array_values(array_filter($this->currentPolicies($b), fn ($p) => $p['expiration'] <= $limit));
    }

    /** @return array{name: string, address: list<string>} */
    public static function holderFor(Client $client): array
    {
        return ['name' => $client->legal_name ?: $client->display_name, 'address' => $client->billingAddressLines()];
    }

    /**
     * Issue a numbered, signed and dated certificate and keep its PDF.
     *
     * @param array{name?: ?string, address?: ?string, remarks?: ?string} $holder overrides for this certificate
     */
    public function issue(Business $b, ?Client $client, array $holder = [], string $trigger = 'staff'): InsuranceCertificate
    {
        if ($missing = $this->missing($b)) throw new DomainException('Complete the insurance settings first: '.implode(', ', $missing).'.');
        $default = $client ? self::holderFor($client) : ['name' => '', 'address' => []];
        $name = trim((string) ($holder['name'] ?? '')) ?: $default['name'];
        if ($name === '') throw new DomainException('Enter the certificate holder’s name.');
        $address = trim((string) ($holder['address'] ?? '')) ?: implode("\n", $default['address']);

        return DB::transaction(function () use ($b, $client, $name, $address, $holder, $trigger) {
            Business::whereKey($b->id)->lockForUpdate()->first();
            $today = $b->localToday();
            $seq = InsuranceCertificate::where('business_id', $b->id)->where('number', 'like', 'COI-'.$today->year.'-%')->count() + 1;
            $cert = new InsuranceCertificate([
                'client_id' => $client?->id,
                'number' => sprintf('COI-%d-%04d', $today->year, $seq),
                'verify_code' => strtolower(Str::random(6).'-'.Str::random(6)),
                'holder_name' => mb_substr($name, 0, 200), 'holder_address' => $address ?: null,
                'data' => $this->snapshot($b, $today, $this->currentPolicies($b, $today), trim((string) ($holder['remarks'] ?? ''))),
                'trigger' => $trigger, 'issued_by' => $trigger === 'staff' ? $this->ctx->user?->id : null, 'issued_at' => now(),
            ]);
            $cert->business_id = $b->id;
            $cert->save();

            $doc = $this->docs->put($b, 'insurance_certificate', $cert->number.'.pdf', $this->render($b, $cert), 'application/pdf');
            $cert->update(['document_id' => $doc->id, 'sha256' => $doc->sha256]);
            Audit::log($b, 'insurance_certificate.issued', $cert, null, ['number' => $cert->number, 'holder' => $cert->holder_name, 'client_id' => $client?->id, 'trigger' => $trigger],
                null, $trigger === 'client' ? 'client' : null);

            return $cert;
        });
    }

    private function snapshot(Business $b, Carbon $date, array $policies, string $remarks = ''): array
    {
        $s = $this->settings($b);

        return [
            'date' => $date->toDateString(),
            'insured' => ['name' => $s['insured_name'], 'address' => $s['insured_address']],
            'producer' => ['name' => $s['producer_name'], 'address' => $s['producer_address'], 'phone' => $s['producer_phone'], 'email' => $s['producer_email'], 'contact' => $s['producer_contact']],
            'policies' => $policies,
            'description' => trim($s['description'].($remarks !== '' ? "\n\n".$remarks : '')),
            'cancellation' => $s['cancellation'],
            'signer' => ['name' => $s['signer_name'], 'title' => $s['signer_title'], 'membership_id' => $s['signer_membership_id']],
        ];
    }

    /** Render a certificate; $preview adds a PREVIEW watermark and leaves the PDF unlocked. */
    public function render(Business $b, InsuranceCertificate $cert, bool $preview = false): string
    {
        $d = $cert->data;
        $signature = null;
        if ($mid = $d['signer']['membership_id'] ?? null) {
            $m = Membership::where('business_id', $b->id)->where('status', 'active')->find($mid);
            if ($m?->signature_document_id) $signature = $this->docs->dataUri(PrivateDocument::where('business_id', $b->id)->find($m->signature_document_id));
        }
        // Insurers are lettered A, B, C… and each coverage row refers to its insurer's letter.
        $insurers = [];
        foreach ($d['policies'] as $p) {
            $k = mb_strtolower($p['insurer'].'|'.$p['naic']);
            $insurers[$k] ??= ['letter' => chr(65 + count($insurers)), 'name' => $p['insurer'], 'naic' => $p['naic']];
        }

        return $this->pdf->render('pdf.insurance-certificate', [
            'b' => $b, 'c' => $cert, 'd' => $d, 'insurers' => $insurers, 'signature' => $signature, 'preview' => $preview,
        ], ! $preview);
    }

    /** A sample certificate from the saved settings; never numbered or stored. */
    public function preview(Business $b): string
    {
        $today = $b->localToday();
        $cert = new InsuranceCertificate([
            'number' => 'COI-PREVIEW', 'verify_code' => 'preview', 'holder_name' => 'Sample Certificate Holder', 'holder_address' => "123 Example Street\nAnytown, ST 00000",
            'issued_at' => now(), 'data' => $this->snapshot($b, $today, $this->currentPolicies($b, $today) ?: $this->settings($b)['policies']),
        ]);

        return $this->render($b, $cert, true);
    }

    /**
     * Issue a certificate for the client and email expiring download links.
     *
     * @param list<string> $emails
     */
    public function send(Business $b, Client $client, array $emails, string $trigger, ?Invoice $invoice = null, ?string $message = null, array $holder = []): InsuranceCertificate
    {
        $emails = array_values(array_unique(array_filter(array_map(fn ($e) => strtolower(trim((string) $e)), $emails))));
        if (! $emails) throw new DomainException('Add at least one recipient email.');
        $cert = $this->issue($b, $client, $holder, $trigger);
        $s = $this->settings($b);
        foreach ($emails as $to) {
            [$token, $raw] = $this->links->issue($b, 'coi', [
                'client_id' => $client->id, 'invoice_id' => $invoice?->id, 'recipient_email' => $to, 'insurance_certificate_id' => $cert->id,
                'allowed_actions' => ['coi'], 'max_uses' => (int) $s['max_downloads'],
            ], (int) $s['link_ttl_days']);
            $this->email->queueInsuranceCertificate($b, $client, $cert, $to, url('/coi/'.$raw), $token, $message);
        }
        Audit::log($b, 'insurance_certificate.sent', $client, null, ['number' => $cert->number, 'recipients' => $emails, 'trigger' => $trigger, 'invoice' => $invoice?->number],
            $trigger === 'client' ? 'Requested by the client from invoice '.$invoice?->number : null, $trigger === 'client' ? 'client' : null);

        return $cert;
    }

    public function void(InsuranceCertificate $cert, string $reason): void
    {
        if ($cert->voided_at) return;
        $cert->update(['voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 255)]);
        PublicToken::where('business_id', $cert->business_id)->where('insurance_certificate_id', $cert->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Audit::log($cert->business_id, 'insurance_certificate.voided', $cert, null, ['number' => $cert->number], $reason);
    }

    /** @return array{state: string, label: string, note: string} shown on the public verification page */
    public function status(InsuranceCertificate $cert, Business $b): array
    {
        if ($cert->voided_at) {
            return ['state' => 'void', 'label' => 'Voided', 'note' => 'Voided on '.$cert->voided_at->timezone($b->timezone)->format('F j, Y').($cert->void_reason ? ' — '.$cert->void_reason : '').'.'];
        }
        $today = $b->localToday()->toDateString();
        $policies = $cert->data['policies'] ?? [];
        $ended = array_filter($policies, fn ($p) => ($p['expiration'] ?? '') <= $today);
        if ($policies && count($ended) === count($policies)) {
            return ['state' => 'expired', 'label' => 'Policy periods ended', 'note' => 'This certificate was genuine when issued, but every policy listed has since reached its expiration date.'];
        }

        return ['state' => 'valid', 'label' => 'Genuine', 'note' => $ended ? 'Some policies listed have since reached their expiration date.' : 'Issued by '.$b->name().' and not voided.'];
    }
}
