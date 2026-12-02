<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Membership;
use App\Models\PrivateDocument;
use App\Services\Insurance\AcordImporter;
use App\Services\Insurance\DeclarationsImporter;
use App\Services\Audit;
use App\Services\Documents\DocumentStore;
use App\Services\Insurance\InsuranceService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff side of the certificate of insurance: settings, preview, issuing and sending to clients. */
class InsuranceController extends Controller
{
    public function __construct(private readonly InsuranceService $insurance) {}

    public function edit()
    {
        $b = $this->biz();

        return view('settings.insurance', [
            's' => $this->insurance->settings($b),
            'missing' => $this->insurance->missing($b),
            'expiring' => $this->insurance->expiringSoon($b),
            'current' => $this->insurance->currentPolicies($b),
            'attestation' => $this->insurance->attestation($b),
            'autoDescription' => $this->insurance->autoDescription($this->insurance->settings($b), $this->insurance->currentPolicies($b) ?: null),
            'attestationText' => $this->insurance->attestationText(array_merge($this->insurance->settings($b), ['signer_name' => $this->insurance->settings($b)['signer_name'] ?: $this->ctx()->user->name],
                array_filter(['signer_name' => old('signer_name'), 'signer_title' => old('signer_title'), 'insured_name' => old('insured_name')]))),
            'mySignature' => (bool) Membership::where('business_id', $b->id)->where('user_id', $this->ctx()->user->id)->value('signature_document_id'),
            'recent' => InsuranceCertificate::with('client')->where('business_id', $b->id)->latest('id')->limit(15)->get(),
            'canManage' => $this->ctx()->can('business.manage'),
        ]);
    }

    public function update(Request $request)
    {
        $b = $this->biz();
        $data = $request->validate([
            'insured_name' => ['required', 'string', 'max:200'],
            'insured_address' => ['nullable', 'string', 'max:400'],
            'producer_name' => ['required', 'string', 'max:200'],
            'producer_address' => ['nullable', 'string', 'max:400'],
            'producer_phone' => ['nullable', 'string', 'max:40'],
            'producer_fax' => ['nullable', 'string', 'max:40'],
            'producer_email' => ['nullable', 'email', 'max:200'],
            'producer_contact' => ['nullable', 'string', 'max:120'],
            'policies' => ['nullable', 'array', 'max:12'],
            'policies.*.type' => ['required', Rule::in(array_keys(InsuranceService::COVERAGE_TYPES))],
            'policies.*.label' => ['nullable', 'string', 'max:120'],
            'policies.*.insurer' => ['required', 'string', 'max:200'],
            'policies.*.naic' => ['nullable', 'string', 'max:10', 'regex:/^[0-9]*$/'],
            'policies.*.policy_number' => ['required', 'string', 'max:60'],
            'policies.*.basis' => ['nullable', Rule::in(array_keys(InsuranceService::BASES))],
            'policies.*.effective' => ['required', 'date'],
            'policies.*.expiration' => ['required', 'date'],
            'policies.*.notes' => ['nullable', 'string', 'max:300'],
            'policies.*.additional_insured' => ['nullable', 'boolean'],
            'policies.*.subrogation_waived' => ['nullable', 'boolean'],
            'policies.*.coverage_form' => ['nullable', 'string', 'max:120'],
            'policies.*.retroactive_date' => ['nullable', 'date'],
            'policies.*.insured_services' => ['nullable', 'string', 'max:300'],
            'policies.*.retention' => ['nullable', 'string', 'max:20', 'regex:/^\s*\$?\s*[0-9,]*(\.[0-9]{0,2})?\s*$/'],
            'policies.*.premium' => ['nullable', 'string', 'max:20', 'regex:/^\s*\$?\s*[0-9,]*(\.[0-9]{0,2})?\s*$/'],
            'policies.*.defense_within_limits' => ['nullable', 'boolean'],
            'policies.*.declarations' => ['nullable', 'string', 'max:30000'],
            'policies.*.limits' => ['nullable', 'array', 'max:6'],
            'policies.*.limits.*.label' => ['nullable', 'string', 'max:80'],
            'policies.*.limits.*.amount' => ['nullable', 'string', 'max:20', 'regex:/^\s*\$?\s*[0-9,]*(\.[0-9]{0,2})?\s*$/'],
            'description' => ['nullable', 'string', 'max:2000'],
            'cancellation' => ['nullable', 'string', 'max:600'],
            'signer_name' => ['required', 'string', 'max:120'],
            'signer_title' => ['nullable', 'string', 'max:120'],
            'attest' => ['nullable', 'boolean'],
            'evidence_document_id' => ['nullable', 'integer'],
            'evidence_date' => ['nullable', 'date'],
            'evidence_producer' => ['nullable', 'string', 'max:200'],
            'link_ttl_days' => ['required', 'integer', 'min:1', 'max:90'],
            'max_downloads' => ['required', 'integer', 'min:1', 'max:50'],
            'allow_client_requests' => ['nullable', 'boolean'],
        ], [
            'policies.*.insurer.required' => 'Each policy needs its insurance company.',
            'policies.*.policy_number.required' => 'Each policy needs a policy number.',
            'policies.*.limits.*.amount.regex' => 'Enter limits as dollar amounts, e.g. 1,000,000.',
            'policies.*.retention.regex' => 'Enter the retention as a dollar amount, e.g. 1,000.',
            'policies.*.premium.regex' => 'Enter the premium as a dollar amount, e.g. 412.',
        ]);
        foreach (array_values($data['policies'] ?? []) as $i => $p) {
            if ($p['expiration'] <= $p['effective']) return back()->withErrors(["policies.$i.expiration" => 'A policy’s expiration date must be after its effective date.'])->withInput();
        }
        $cents = fn ($v) => ($v = preg_replace('/[^0-9.]/', '', (string) $v)) === '' ? null : (int) round((float) $v * 100);
        $policies = array_map(function ($p) use ($b, $cents) {
            $p['limits'] = array_map(fn ($l) => ['label' => $l['label'] ?? '', 'amount' => $cents($l['amount'] ?? '')], array_values($p['limits'] ?? []));
            $p['retention'] = $cents($p['retention'] ?? '');
            $p['premium'] = $cents($p['premium'] ?? '');
            $p['declarations'] = $this->declarationsFor($b, $p['declarations'] ?? null);

            return $this->insurance->normalizePolicy($p);
        }, array_values($data['policies'] ?? []));
        usort($policies, fn ($a, $c) => [$a['expiration'] < $b->localToday()->toDateString(), $a['effective']] <=> [$c['expiration'] < $b->localToday()->toDateString(), $c['effective']]);

        $current = $this->insurance->settings($b);
        $settings = array_merge(collect($data)->except(['attest', 'evidence_document_id', 'evidence_date', 'evidence_producer'])->all(), [
            'policies' => $policies,
            'cancellation' => trim((string) ($data['cancellation'] ?? '')) ?: InsuranceService::DEFAULT_CANCELLATION,
            'allow_client_requests' => $request->boolean('allow_client_requests'),
            'attestation' => $current['attestation'],
            'evidence' => $current['evidence'],
        ]);
        // A newly imported carrier certificate becomes the supporting evidence on file.
        if (! empty($data['evidence_document_id']) && ($doc = PrivateDocument::where('business_id', $b->id)->where('kind', 'insurance_evidence')->find($data['evidence_document_id']))) {
            $settings['evidence'] = ['document_id' => $doc->id, 'date' => $data['evidence_date'] ?? null, 'producer' => $data['evidence_producer'] ?? null,
                'sha256' => $doc->sha256, 'name' => $doc->original_name, 'uploaded_at' => $doc->created_at?->toIso8601String()];
        }
        $user = $this->ctx()->user;
        if ($request->boolean('attest')) {
            $settings['attestation'] = [
                'user_id' => $user->id, 'membership_id' => Membership::where('business_id', $b->id)->where('user_id', $user->id)->value('id'),
                'name' => $settings['signer_name'], 'title' => $settings['signer_title'] ?? '', 'email' => $user->email,
                'at' => now()->toIso8601String(), 'hash' => $this->insurance->attestedHash($settings + $current),
            ];
        }
        $before = $b->insurance_settings;
        $b->update(['insurance_settings' => $settings]);
        Audit::log($b, $request->boolean('attest') ? 'insurance.attested' : 'insurance.settings_updated', $b, $before, collect($settings)->except('attestation')->all()
            + ['attested' => $request->boolean('attest')], $request->boolean('attest') ? $this->insurance->attestationText($settings + $current) : null);

        return $this->to('/settings/insurance', 'Insurance details saved'.($request->boolean('attest') ? ' and attested' : '').'.'
            .($this->insurance->ready($b) ? '' : ' Still needed: '.implode(', ', $this->insurance->missing($b)).'.'));
    }

    /**
     * Read a carrier document and pre-fill the form for review (nothing is saved until the user saves):
     * an ACORD 25 certificate, or a policy declarations page (detected from its text).
     */
    public function import(Request $request, AcordImporter $acord, DeclarationsImporter $declarations, DocumentStore $docs)
    {
        $b = $this->biz();
        $request->validate(['certificate' => ['required', 'file', 'mimes:pdf', 'max:'.config('finance.storage.max_upload_kb')]]);
        $bytes = (string) file_get_contents($request->file('certificate')->getRealPath());
        $pages = $declarations->pages($bytes);
        $kind = $pages ? 'declarations' : 'certificate';
        $parsed = $pages ? $declarations->fromPages($pages) : $acord->parse($bytes);
        $doc = $docs->storeUpload($b, $request->file('certificate'), 'insurance_evidence', ['application/pdf']);
        $current = $this->insurance->settings($b);

        // Start from the saved details. A certificate overlays agency and insured; declarations only fill blanks.
        $s = $current;
        foreach ($parsed['settings'] as $k => $v) {
            if ($k !== 'policies' && ($kind === 'certificate' || trim((string) $current[$k]) === '')) $s[$k] = $v;
        }
        // Merge policies by number and coverage, keeping details the document doesn't state and other carriers' policies.
        $policies = $current['policies'];
        foreach ($parsed['settings']['policies'] ?? [] as $p) {
            if ($kind === 'declarations' && $p['declarations']) {
                $p['declarations'] += ['document_id' => $doc->id, 'name' => $doc->original_name, 'sha256' => $doc->sha256, 'uploaded_at' => $doc->created_at?->toIso8601String()];
            }
            $at = collect($policies)->search(fn ($e) => strtoupper($e['policy_number']) === strtoupper($p['policy_number']) && $e['type'] === $p['type']);
            $p = array_filter($p, fn ($v) => $v !== null && $v !== '' && $v !== [] && $v !== false);
            if ($at === false) $policies[] = $this->insurance->normalizePolicy($p);
            else $policies[$at] = $this->insurance->normalizePolicy(array_merge($policies[$at], $p));
        }
        $money = fn ($c) => $c !== null ? number_format($c / 100, $c % 100 ? 2 : 0) : '';
        $input = collect($s)->only(['insured_name', 'insured_address', 'producer_name', 'producer_address', 'producer_phone', 'producer_fax', 'producer_email', 'producer_contact',
            'description', 'cancellation', 'signer_name', 'signer_title', 'link_ttl_days', 'max_downloads'])->all();
        $input['allow_client_requests'] = $s['allow_client_requests'] ? '1' : '0';
        $input['policies'] = array_map(fn ($p) => array_merge($p, [
            'label' => $p['label'] === (InsuranceService::COVERAGE_TYPES[$p['type']] ?? null) ? '' : $p['label'],
            'limits' => array_map(fn ($l) => ['label' => $l['label'], 'amount' => $money($l['amount'])], $p['limits']),
            'retention' => $money($p['retention']), 'premium' => $money($p['premium']),
            'declarations' => $p['declarations'] ? json_encode($p['declarations']) : '',
            'additional_insured' => $p['additional_insured'] ? '1' : '0', 'subrogation_waived' => $p['subrogation_waived'] ? '1' : '0', 'defense_within_limits' => $p['defense_within_limits'] ? '1' : '0',
        ]), $policies);
        if ($kind === 'certificate') $input += ['evidence_document_id' => $doc->id, 'evidence_date' => $parsed['certificate_date'], 'evidence_producer' => $parsed['producer']];
        if (! trim((string) $input['signer_name'])) $input['signer_name'] = $this->ctx()->user->name;
        Audit::log($b, $kind === 'declarations' ? 'insurance.declarations_imported' : 'insurance.certificate_imported', $b, null,
            ['document_id' => $doc->id, 'policies' => count($parsed['settings']['policies'] ?? []), 'date' => $parsed['certificate_date']]);

        return redirect('/b/'.$b->ulid.'/settings/insurance')->withInput($input)->with('imported', [
            'kind' => $kind, 'count' => count($parsed['settings']['policies'] ?? []), 'date' => $parsed['certificate_date'], 'producer' => $parsed['producer'],
            'policy_number' => $parsed['policy_number'] ?? null, 'warnings' => $parsed['warnings'],
        ]);
    }

    /** Declarations details posted back with a policy; the stored PDF must belong to this business. */
    private function declarationsFor($b, ?string $json): ?array
    {
        $d = $this->insurance->normalizeDeclarations($json);
        if (! $d) return null;
        $doc = $d['document_id'] ? PrivateDocument::where('business_id', $b->id)->where('kind', 'insurance_evidence')->find($d['document_id']) : null;
        // File facts come from the stored document, not from the form.
        $d = array_merge($d, $doc ? ['name' => $doc->original_name, 'sha256' => $doc->sha256, 'uploaded_at' => $doc->created_at?->toIso8601String()] : ['document_id' => null, 'sha256' => null]);

        return $d;
    }

    /** A policy's declarations page PDF on file. */
    public function declarations(int $doc, DocumentStore $docs)
    {
        $b = $this->biz();
        $ids = array_filter(array_map(fn ($p) => $p['declarations']['document_id'] ?? null, $this->insurance->settings($b)['policies']));
        abort_unless(in_array($doc, $ids, true), 404);
        $file = PrivateDocument::where('business_id', $b->id)->findOrFail($doc);

        return $docs->download($file, $file->original_name, true);
    }

    /** The carrier certificate on file (supporting evidence for the attestation). */
    public function evidence(DocumentStore $docs)
    {
        $b = $this->biz();
        $id = $this->insurance->settings($b)['evidence']['document_id'] ?? null;
        $doc = $id ? PrivateDocument::where('business_id', $b->id)->find($id) : null;
        abort_unless($doc, 404);

        return $docs->download($doc, $doc->original_name, true);
    }

    public function preview()
    {
        return response($this->insurance->preview($this->biz()), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Certificate of insurance preview.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    private function holder(Request $request): array
    {
        $h = $request->validate([
            'holder_name' => ['nullable', 'string', 'max:200'], 'holder_address' => ['nullable', 'string', 'max:400'], 'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        return ['name' => $h['holder_name'] ?? null, 'address' => $h['holder_address'] ?? null, 'remarks' => $h['remarks'] ?? null];
    }

    /** Issue a certificate for the client and download it (no email). */
    public function issue(Request $request, int $id, DocumentStore $docs)
    {
        $b = $this->biz();
        $client = Client::where('business_id', $b->id)->findOrFail($id);
        $cert = $this->insurance->issue($b, $client, $this->holder($request));

        return $docs->download($cert->document, $cert->number.' '.preg_replace('/[^A-Za-z0-9 .-]+/', '', $client->display_name).'.pdf');
    }

    public function send(Request $request, int $id)
    {
        $b = $this->biz();
        $client = Client::with('contacts')->where('business_id', $b->id)->findOrFail($id);
        $this->mergeRecipients($request);
        $data = $request->validate(['recipients' => ['nullable', 'string', 'max:1000'], 'message' => ['nullable', 'string', 'max:1000']]);
        $emails = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) ($data['recipients'] ?? '')))));
        if (! $emails) return back()->withErrors(['coi_recipients' => 'Choose or enter at least one recipient.'])->withInput();
        foreach ($emails as $e) {
            if (! filter_var($e, FILTER_VALIDATE_EMAIL)) return back()->withErrors(['coi_recipients' => 'Invalid email: '.$e])->withInput();
        }
        $cert = $this->insurance->send($b, $client, $emails, 'staff', null, $data['message'] ?? null, $this->holder($request));

        return back()->with('status', "Certificate {$cert->number} sent to ".count($emails).' recipient(s). The link expires in '.$this->insurance->settings($b)['link_ttl_days'].' days.');
    }

    public function download(int $id, DocumentStore $docs)
    {
        $cert = InsuranceCertificate::with('document')->where('business_id', $this->biz()->id)->findOrFail($id);

        return $docs->download($cert->document, $cert->number.'.pdf');
    }

    public function void(Request $request, int $id)
    {
        $cert = InsuranceCertificate::where('business_id', $this->biz()->id)->findOrFail($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
        $this->insurance->void($cert, $reason);

        return back()->with('status', 'Certificate '.$cert->number.' voided. Its download links stop working and the verification page shows it as voided.');
    }
}
