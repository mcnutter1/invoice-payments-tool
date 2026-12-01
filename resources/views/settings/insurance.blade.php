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
    each certificate you send is numbered, signed and dated automatically, stored exactly as delivered, and carries a link the holder can use to verify it.
</p>
@if ($missing)<div class="alert alert-warn mt-3">Still needed: {{ implode(', ', $missing) }}.</div>@endif
@foreach ($expiring as $p)
    <div class="alert alert-warn mt-3">{{ $p['label'] }} ({{ $p['policy_number'] }}) expires {{ \Illuminate\Support\Carbon::parse($p['expiration'])->format('F j, Y') }} — add the renewal policy so certificates keep showing current coverage.</div>
@endforeach

<form method="post" action="{{ $bu }}/settings/insurance" class="mt-4 space-y-4">@csrf
<fieldset class="space-y-4" {{ $dis }}>
    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card card-body space-y-3">
            <h2>Insurance agency (producer)</h2>
            <div><label class="label" for="producer_name">Agency name</label><input class="input" id="producer_name" name="producer_name" value="{{ old('producer_name', $s['producer_name']) }}" required maxlength="200" placeholder="e.g. biBERK"></div>
            <div><label class="label" for="producer_address">Address</label><textarea class="input" id="producer_address" name="producer_address" rows="3" maxlength="400">{{ old('producer_address', $s['producer_address']) }}</textarea></div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="label" for="producer_phone">Phone</label><input class="input" id="producer_phone" name="producer_phone" value="{{ old('producer_phone', $s['producer_phone']) }}" maxlength="40"></div>
                <div><label class="label" for="producer_email">Email</label><input class="input" id="producer_email" name="producer_email" type="email" value="{{ old('producer_email', $s['producer_email']) }}" maxlength="200">
                    @error('producer_email')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
            </div>
            <div><label class="label" for="producer_contact">Contact name <span class="font-normal text-slate-500">(optional)</span></label><input class="input" id="producer_contact" name="producer_contact" value="{{ old('producer_contact', $s['producer_contact']) }}" maxlength="120"></div>
        </div>
        <div class="card card-body space-y-3">
            <h2>Insured</h2>
            <div><label class="label" for="insured_name">Named insured</label><input class="input" id="insured_name" name="insured_name" value="{{ old('insured_name', $s['insured_name']) }}" required maxlength="200"><p class="hint">Exactly as it appears on your policies.</p></div>
            <div><label class="label" for="insured_address">Address</label><textarea class="input" id="insured_address" name="insured_address" rows="3" maxlength="400">{{ old('insured_address', $s['insured_address']) }}</textarea></div>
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
            <div><label class="label" for="description">Description of operations / remarks</label><textarea class="input" id="description" name="description" rows="4" maxlength="2000" placeholder="e.g. IT consulting and managed services.">{{ old('description', $s['description']) }}</textarea>
                <p class="hint">Printed on every certificate. You can add holder-specific remarks when sending.</p></div>
            <div><label class="label" for="cancellation">Cancellation notice</label><textarea class="input" id="cancellation" name="cancellation" rows="3" maxlength="600">{{ old('cancellation', $s['cancellation']) }}</textarea></div>
        </div>
        <div class="card card-body space-y-3">
            <h2>Signature &amp; delivery</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="label" for="signer_name">Authorized representative</label><input class="input" id="signer_name" name="signer_name" value="{{ old('signer_name', $s['signer_name']) }}" required maxlength="120"></div>
                <div><label class="label" for="signer_title">Title</label><input class="input" id="signer_title" name="signer_title" value="{{ old('signer_title', $s['signer_title']) }}" maxlength="120" placeholder="e.g. Managing Member"></div>
            </div>
            <div><label class="label" for="signer_membership_id">Signature</label>
                <select class="input" id="signer_membership_id" name="signer_membership_id"><option value="">Typed signature (/s/ name)</option>
                    @foreach ($signers as $m)<option value="{{ $m->id }}" @selected((int) old('signer_membership_id', $s['signer_membership_id']) === $m->id) @disabled(! $m->signature_document_id)>{{ $m->user?->label() }}{{ $m->signature_document_id ? '’s saved signature' : ' (no saved signature)' }}</option>@endforeach
                </select><p class="hint">Certificates are signed and dated automatically when issued. Members save a signature under “My signature”.</p></div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="label" for="link_ttl_days">Download link expires after (days)</label><input class="input" id="link_ttl_days" name="link_ttl_days" type="number" min="1" max="90" value="{{ old('link_ttl_days', $s['link_ttl_days']) }}"></div>
                <div><label class="label" for="max_downloads">Downloads allowed per link</label><input class="input" id="max_downloads" name="max_downloads" type="number" min="1" max="50" value="{{ old('max_downloads', $s['max_downloads']) }}"></div>
            </div>
            <label class="flex items-start gap-2 text-sm"><input type="hidden" name="allow_client_requests" value="0"><input class="check mt-0.5" type="checkbox" name="allow_client_requests" value="1" @checked(old('allow_client_requests', $s['allow_client_requests']))> Let clients request a certificate from their invoice page</label>
        </div>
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
