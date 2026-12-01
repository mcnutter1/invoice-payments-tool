<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Membership;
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
            'signers' => Membership::with('user')->where('business_id', $b->id)->where('status', 'active')->get(),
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
            'policies.*.limits' => ['nullable', 'array', 'max:6'],
            'policies.*.limits.*.label' => ['nullable', 'string', 'max:80'],
            'policies.*.limits.*.amount' => ['nullable', 'string', 'max:20', 'regex:/^\s*\$?\s*[0-9,]*(\.[0-9]{0,2})?\s*$/'],
            'description' => ['nullable', 'string', 'max:2000'],
            'cancellation' => ['nullable', 'string', 'max:600'],
            'signer_name' => ['required', 'string', 'max:120'],
            'signer_title' => ['nullable', 'string', 'max:120'],
            'signer_membership_id' => ['nullable', 'integer'],
            'link_ttl_days' => ['required', 'integer', 'min:1', 'max:90'],
            'max_downloads' => ['required', 'integer', 'min:1', 'max:50'],
            'allow_client_requests' => ['nullable', 'boolean'],
        ], [
            'policies.*.insurer.required' => 'Each policy needs its insurance company.',
            'policies.*.policy_number.required' => 'Each policy needs a policy number.',
            'policies.*.limits.*.amount.regex' => 'Enter limits as dollar amounts, e.g. 1,000,000.',
        ]);
        foreach (array_values($data['policies'] ?? []) as $i => $p) {
            if ($p['expiration'] <= $p['effective']) return back()->withErrors(["policies.$i.expiration" => 'A policy’s expiration date must be after its effective date.'])->withInput();
        }
        if (! empty($data['signer_membership_id']) && ! Membership::where('business_id', $b->id)->whereKey($data['signer_membership_id'])->exists()) {
            $data['signer_membership_id'] = null;
        }
        $policies = array_map(function ($p) {
            $p['limits'] = array_map(fn ($l) => ['label' => $l['label'] ?? '', 'amount' => ($v = preg_replace('/[^0-9.]/', '', (string) ($l['amount'] ?? ''))) === '' ? null : (int) round((float) $v * 100)],
                array_values($p['limits'] ?? []));

            return $this->insurance->normalizePolicy($p);
        }, array_values($data['policies'] ?? []));
        usort($policies, fn ($a, $c) => [$a['expiration'] < $b->localToday()->toDateString(), $a['effective']] <=> [$c['expiration'] < $b->localToday()->toDateString(), $c['effective']]);

        $settings = array_merge($data, [
            'policies' => $policies,
            'cancellation' => trim((string) ($data['cancellation'] ?? '')) ?: InsuranceService::DEFAULT_CANCELLATION,
            'allow_client_requests' => $request->boolean('allow_client_requests'),
        ]);
        $before = $b->insurance_settings;
        $b->update(['insurance_settings' => $settings]);
        Audit::log($b, 'insurance.settings_updated', $b, $before, $settings);

        return $this->to('/settings/insurance', 'Insurance details saved.'.($this->insurance->ready($b) ? '' : ' Still needed: '.implode(', ', $this->insurance->missing($b)).'.'));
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
