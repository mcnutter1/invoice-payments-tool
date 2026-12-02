@extends('layouts.app')
@php
    $dis = $canManage ? '' : 'disabled';
    $rows = old('policies') !== null ? array_fill_keys(array_keys((array) old('policies')), null) : $s['policies'];
    $presets = [
        'professional' => ['Each claim', 'Aggregate'], 'cyber' => ['Each claim', 'Aggregate'],
        'general' => ['Each occurrence', 'General aggregate', 'Products-completed operations aggregate', 'Personal & advertising injury'],
        'auto' => ['Combined single limit (each accident)'], 'umbrella' => ['Each occurrence', 'Aggregate'],
        'workers_comp' => ['E.L. each accident', 'E.L. disease — each employee', 'E.L. disease — policy limit'], 'property' => ['Building / contents'], 'other' => [],
    ];
@endphp
@section('title', 'Certificate of insurance')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1>Certificate of insurance</h1>
    <div class="flex items-center gap-2">
        <span class="chip {{ $missing ? 'chip-amber' : 'chip-green' }}">{{ $missing ? 'Incomplete' : 'Ready to send' }}</span>
        @if ($canManage)<a class="btn btn-sm" href="{{ $bu }}/settings/insurance/preview" target="_blank" rel="noopener">Open preview</a>@endif
    </div>
</div>
<p class="mt-1 max-w-3xl text-sm text-slate-600">
    Your own evidence-of-coverage certificate. Enter your agency and policies once (copy them from your carrier’s certificate or declarations page);
    each certificate you send is numbered, dated and carries your attestation automatically, is stored exactly as delivered, and has a link the holder can use to verify it.
</p>
@if ($imported = session('imported'))
    <div class="alert alert-info mt-3">
        @if (($imported['kind'] ?? 'certificate') === 'declarations')
            <strong>Read the declarations page for policy {{ $imported['policy_number'] ?: '' }}{{ $imported['date'] ? ' issued '.\Illuminate\Support\Carbon::parse($imported['date'])->format('M j, Y') : '' }} ({{ $imported['count'] }} coverage{{ $imported['count'] === 1 ? '' : 's' }}).</strong>
            Retroactive date, retention, insured services, premium, sub-limits and the forms schedule were added to the matching policies (open “Declarations page details”); the PDF is kept on file.
        @else
            <strong>Read {{ $imported['count'] }} polic{{ $imported['count'] === 1 ? 'y' : 'ies' }} from the {{ $imported['producer'] ?: 'carrier' }} certificate{{ $imported['date'] ? ' dated '.\Illuminate\Support\Carbon::parse($imported['date'])->format('M j, Y') : '' }}.</strong>
        @endif
        Nothing is saved yet — review the details below, confirm the attestation, and save.
        @if ($imported['warnings'])<ul class="mt-1 list-disc pl-5">@foreach ($imported['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul>@endif
    </div>
@elseif ($missing)<div class="alert alert-warn mt-3">Still needed: {{ implode(', ', $missing) }}.</div>@endif
@foreach ($expiring as $p)
    <div class="alert alert-warn mt-3">{{ $p['label'] }} ({{ $p['policy_number'] }}) expires {{ \Illuminate\Support\Carbon::parse($p['expiration'])->format('F j, Y') }} — add the renewal policy so certificates keep showing current coverage.</div>
@endforeach

@if ($canManage)
<form method="post" action="{{ $bu }}/settings/insurance/import" enctype="multipart/form-data" class="card card-body mt-4 flex flex-wrap items-end justify-between gap-3">@csrf
    <div class="min-w-0">
        <h2>Import from your carrier’s documents</h2>
        <p class="hint mt-1">Upload the ACORD 25 certificate your carrier or agent issued, or your policy (declarations page) PDF. From a certificate we read the agency, insured, insurers, policies, dates and limits;
            from declarations we add the retroactive date, retention, insured services, premium, sub-limits and forms schedule. Everything is filled in for you to review, and the PDF is kept on file as supporting evidence.</p>
        @error('certificate')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
    </div>
    <div class="flex flex-wrap items-center gap-2"><input class="input max-w-xs" type="file" name="certificate" accept="application/pdf" required aria-label="Carrier certificate or declarations (PDF)"><button class="btn">Read document</button></div>
</form>
@endif

<form method="post" action="{{ $bu }}/settings/insurance" class="mt-4 space-y-4">@csrf
@if (old('evidence_document_id'))
    <input type="hidden" name="evidence_document_id" value="{{ old('evidence_document_id') }}"><input type="hidden" name="evidence_date" value="{{ old('evidence_date') }}"><input type="hidden" name="evidence_producer" value="{{ old('evidence_producer') }}">
@endif
<fieldset class="space-y-4" {{ $dis }}>
    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card card-body space-y-3">
            <h2>Insurance agency (producer)</h2>
            <div><label class="label" for="producer_name">Agency name</label><input class="input" id="producer_name" name="producer_name" value="{{ old('producer_name', $s['producer_name']) }}" required maxlength="200" placeholder="e.g. biBERK"></div>
            <div><label class="label" for="producer_address">Address</label><textarea class="input" id="producer_address" name="producer_address" rows="3" maxlength="400">{{ old('producer_address', $s['producer_address']) }}</textarea></div>
            <div class="grid gap-3 sm:grid-cols-3">
                <div><label class="label" for="producer_phone">Phone</label><input class="input" id="producer_phone" name="producer_phone" value="{{ old('producer_phone', $s['producer_phone']) }}" maxlength="40"></div>
                <div><label class="label" for="producer_fax">Fax</label><input class="input" id="producer_fax" name="producer_fax" value="{{ old('producer_fax', $s['producer_fax']) }}" maxlength="40"></div>
                <div><label class="label" for="producer_email">Email</label><input class="input" id="producer_email" name="producer_email" type="email" value="{{ old('producer_email', $s['producer_email']) }}" maxlength="200">
                    @error('producer_email')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
            </div>
            <div><label class="label" for="producer_contact">Contact name <span class="font-normal text-slate-500">(optional)</span></label><input class="input" id="producer_contact" name="producer_contact" value="{{ old('producer_contact', $s['producer_contact']) }}" maxlength="120"></div>
        </div>
        <div class="card card-body space-y-3">
            <h2>Insured</h2>
            <div><label class="label" for="insured_name">Named insured</label><input class="input" id="insured_name" name="insured_name" value="{{ old('insured_name', $s['insured_name']) }}" required maxlength="200"><p class="hint">Exactly as it appears on your policies.</p></div>
            <div><label class="label" for="insured_address">Address</label><textarea class="input" id="insured_address" name="insured_address" rows="3" maxlength="400">{{ old('insured_address', $s['insured_address']) }}</textarea></div>
            <div class="rounded-lg bg-slate-50 p-3 text-sm">
                <span class="label">Carrier certificate on file</span>
                @if (old('evidence_document_id'))
                    New certificate from {{ old('evidence_producer') ?: 'your carrier' }}{{ old('evidence_date') ? ' dated '.\Illuminate\Support\Carbon::parse(old('evidence_date'))->format('M j, Y') : '' }} — kept on file when you save.
                @elseif ($s['evidence'])
                    <a href="{{ $bu }}/settings/insurance/evidence" target="_blank" rel="noopener">{{ $s['evidence']['producer'] ?: 'Carrier' }} certificate{{ $s['evidence']['date'] ? ' dated '.\Illuminate\Support\Carbon::parse($s['evidence']['date'])->format('M j, Y') : '' }}</a>
                    <span class="text-slate-500">· referenced on certificates you issue; not shared publicly.</span>
                @else
                    <span class="text-slate-500">None yet — import your carrier’s certificate above to keep it as evidence.</span>
                @endif
                @php $decs = collect($s['policies'])->filter(fn ($p) => ! empty($p['declarations']['document_id']))->unique(fn ($p) => $p['declarations']['document_id']); @endphp
                @if ($decs->isNotEmpty())
                    <span class="label mt-2">Declarations on file</span>
                    @foreach ($decs as $p)
                        <div><a href="{{ $bu }}/settings/insurance/declarations/{{ $p['declarations']['document_id'] }}" target="_blank" rel="noopener">Policy {{ $p['policy_number'] }} declarations{{ $p['declarations']['issued'] ? ' issued '.\Illuminate\Support\Carbon::parse($p['declarations']['issued'])->format('M j, Y') : '' }}</a></div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>

    <div class="card card-body" data-repeater data-limit-presets="{{ json_encode($presets) }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2>Policies</h2>
            <button type="button" class="btn btn-sm" data-repeater-add>+ Add policy</button>
        </div>
        <p class="hint mt-1">Only policies in force on the day a certificate is issued are printed on it. Add your renewal before the expiration date and old policies drop off automatically.</p>
        @error('policies.*')<div class="alert alert-warn mt-2">{{ $message }}</div>@enderror
        <div class="mt-3 space-y-3" data-repeater-list>
            @foreach ($rows as $i => $p)
                @include('settings._insurance-policy', ['i' => $i, 'p' => $p])
            @endforeach
        </div>
        <template data-repeater-template>@include('settings._insurance-policy', ['i' => '__I__', 'p' => null])</template>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card card-body space-y-3">
            <h2>Wording</h2>
            <div><label class="label" for="description">Description of operations / remarks</label><textarea class="input" id="description" name="description" rows="4" maxlength="2000" placeholder="{{ $autoDescription ?: 'e.g. IT consulting and managed services.' }}">{{ old('description', $s['description']) }}</textarea>
                <p class="hint">Printed on every certificate. Leave blank to use the wording shown, built from your policies (services, claims-made terms, sub-limits). You can add holder-specific remarks when sending.</p></div>
            <div><label class="label" for="cancellation">Cancellation notice</label><textarea class="input" id="cancellation" name="cancellation" rows="3" maxlength="600">{{ old('cancellation', $s['cancellation']) }}</textarea></div>
        </div>
        <div class="card card-body space-y-3">
            <h2>Delivery</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="label" for="link_ttl_days">Download link expires after (days)</label><input class="input" id="link_ttl_days" name="link_ttl_days" type="number" min="1" max="90" value="{{ old('link_ttl_days', $s['link_ttl_days']) }}"></div>
                <div><label class="label" for="max_downloads">Downloads allowed per link</label><input class="input" id="max_downloads" name="max_downloads" type="number" min="1" max="50" value="{{ old('max_downloads', $s['max_downloads']) }}"></div>
            </div>
            <label class="flex items-start gap-2 text-sm"><input type="hidden" name="allow_client_requests" value="0"><input class="check mt-0.5" type="checkbox" name="allow_client_requests" value="1" @checked(old('allow_client_requests', $s['allow_client_requests']))> Let clients request a certificate from their invoice page</label>
        </div>
    </div>

    <div id="attestation" class="card card-body space-y-3 scroll-mt-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2>Attestation</h2>
            @if ($attestation)
                <span class="chip chip-green">Attested {{ \Illuminate\Support\Carbon::parse($attestation['at'])->timezone($biz->timezone)->format('M j, Y') }} by {{ $attestation['name'] }}</span>
            @elseif ($s['attestation'])
                <span class="chip chip-amber">Needs a new attestation — details changed</span>
            @else
                <span class="chip chip-amber">Not attested</span>
            @endif
        </div>
        <p class="text-sm text-slate-600">Certificates can’t carry an insurer’s authorized signature. Instead, you attest — as the insured’s signer — that the policies are valid and in force. The attestation is printed on every certificate with your name, title and the date, and is recorded in the audit log. Any change to the insured, the policies or the signer needs a new attestation.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <div><label class="label" for="signer_name">Attesting signer</label><input class="input" id="signer_name" name="signer_name" value="{{ old('signer_name', $s['signer_name'] ?: $ctx->user->name) }}" required maxlength="120"></div>
            <div><label class="label" for="signer_title">Title</label><input class="input" id="signer_title" name="signer_title" value="{{ old('signer_title', $s['signer_title']) }}" maxlength="120" placeholder="e.g. Managing Member"></div>
        </div>
        <blockquote class="rounded-lg border-l-4 border-brand-600 bg-slate-50 p-3 text-sm italic text-slate-700" data-attest-text="{{ \App\Services\Insurance\InsuranceService::ATTESTATION }}">{{ $attestationText }}</blockquote>
        <label class="flex items-start gap-2 text-sm font-medium"><input type="hidden" name="attest" value="0"><input class="check mt-0.5" type="checkbox" name="attest" value="1" @checked(old('attest'))>
            <span>I am <span data-attest-name>{{ old('signer_name', $s['signer_name'] ?: $ctx->user->name) }}</span> (signed in as {{ $ctx->user->email }}) and I make this attestation.</span></label>
        <p class="hint">Signed with {{ $mySignature ? 'your saved signature' : 'a typed /s/ signature (save a signature under “My signature” to use it instead)' }}. Leave unchecked to save other changes without re-attesting.</p>
    </div>
    <div><button class="btn btn-primary">Save insurance details</button></div>
</fieldset>
</form>

@if ($canManage)
<details class="card mt-4" @if (session('status') && str_contains((string) session('status'), 'Insurance')) open @endif>
    <summary class="card-head cursor-pointer list-none"><h2>Preview</h2><span class="text-xs text-slate-500">Sample holder · marked PREVIEW</span></summary>
    <div class="card-body pt-0"><iframe src="{{ $bu }}/settings/insurance/preview" title="Certificate preview" loading="lazy" class="h-[52rem] w-full rounded border border-slate-200 bg-white"></iframe></div>
</details>
@endif

@if ($recent->isNotEmpty())
<div class="card mt-4 overflow-x-auto">
    <div class="card-head"><h2>Recently issued</h2></div>
    <table class="tbl"><thead><tr><th>Certificate</th><th>Issued</th><th>Holder</th><th>Status</th><th></th></tr></thead><tbody>
    @foreach ($recent as $c)
        <tr>
            <td class="font-mono text-sm">{{ $c->number }}</td>
            <td class="whitespace-nowrap">{{ $c->issued_at->timezone($biz->timezone)->format('M j, Y') }}@if ($c->trigger === 'client')<div class="text-xs text-slate-500">Requested by client</div>@endif</td>
            <td>{{ $c->holder_name }}@if ($c->client)<div class="text-xs"><a href="{{ $bu }}/clients/{{ $c->client_id }}">{{ $c->client->display_name }}</a></div>@endif</td>
            <td>@if ($c->voided_at)<span class="chip chip-red">Voided</span>@else<span class="chip chip-green">Issued</span>@endif</td>
            <td class="whitespace-nowrap text-right"><a class="btn btn-ghost btn-sm" href="{{ $bu }}/insurance-certificates/{{ $c->id }}">PDF</a> <a class="btn btn-ghost btn-sm" href="{{ $c->verifyUrl() }}" target="_blank" rel="noopener">Verify page</a></td>
        </tr>
    @endforeach
    </tbody></table>
</div>
@endif
@endsection
