@extends('layouts.app')
@section('title', $client->display_name)
@section('content')
<div class="flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1>{{ $client->display_name }}</h1>
        <p class="text-sm text-slate-500">{{ $client->legal_name }} @if($client->tax_exempt)<span class="chip chip-violet ml-2">Tax exempt</span>@endif @include('partials.status', ['s' => $client->status])</p>
    </div>
    <div class="flex flex-wrap gap-2">
        @if ($ctx->can('invoices.manage'))<a class="btn btn-primary" href="{{ $bu }}/invoices/new?client={{ $client->id }}">New invoice</a>@endif
        @if ($ctx->can('payments.record'))<a class="btn" href="{{ $bu }}/payments/new?client={{ $client->id }}">Receive payment</a>@endif
        @if ($ctx->can('contracts.manage'))<a class="btn" href="{{ $bu }}/contracts/new?client={{ $client->id }}">New contract</a>@endif
        @if ($ctx->can('invoices.view'))<a class="btn" href="{{ $bu }}/clients/{{ $client->id }}/statement">Statement</a>@endif
        @if ($ctx->can('invoices.send'))
            <details class="relative" data-menu>
                <summary class="btn list-none" aria-label="Send documents">Send documents <span aria-hidden="true">▾</span></summary>
                <div class="menu right-0">
                    <a href="?w9=1#w9">Form W-9 <span class="block text-xs text-slate-500">Taxpayer information</span></a>
                    <a href="?coi=1#coi">Certificate of insurance <span class="block text-xs text-slate-500">Evidence of coverage</span></a>
                </div>
            </details>
        @endif
        @if ($ctx->can('clients.manage'))
            <a class="btn" href="{{ $bu }}/clients/{{ $client->id }}/edit">Edit</a>
            <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/archive">@csrf<button class="btn btn-ghost">{{ $client->status === 'archived' ? 'Restore' : 'Archive' }}</button></form>
        @endif
    </div>
</div>
@if ($revenue || $values)
<div class="mt-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
    @if ($revenue)
    <div class="metric"><div class="metric-label">Annual recurring revenue</div><div class="metric-value">@money($revenue['arr'])</div><div class="metric-note">@money($revenue['mrr'])/mo · {{ $revenue['count'] }} active plan(s)</div></div>
    @endif
    @if ($values)
    <div class="metric"><div class="metric-label">Lifetime billed</div><div class="metric-value">@money($values['billed'])</div><div class="metric-note">Issued invoices, incl. tax</div></div>
    @if ($values['collected'] !== null)<div class="metric"><div class="metric-label">Collected</div><div class="metric-value">@money($values['collected'])</div><div class="metric-note">Payments received</div></div>@endif
    <div class="metric"><div class="metric-label">Open balance</div><div class="metric-value">@money($balance)</div><div @class(['metric-note', 'font-medium text-red-700' => $values['overdue'] > 0])>{{ $values['overdue'] > 0 ? \App\Support\Money::format($values['overdue']).' overdue' : 'Nothing overdue' }}</div></div>
    @endif
</div>
@endif
<div class="mt-6 grid gap-4 lg:grid-cols-3">
    <div class="space-y-4">
        <div class="card card-body">
            <dl class="dl">
                @if (! $values)<dt>Open balance</dt><dd class="font-semibold">@money($balance)</dd>@endif
                @if ($credit > 0)<dt>Unapplied credit</dt><dd>@money($credit)</dd>@endif
                <dt>Email</dt><dd>{{ $client->email ?: '—' }}</dd>
                <dt>Phone</dt><dd>{{ $client->phone ?: '—' }}</dd>
                <dt>Billing</dt><dd>{!! nl2br(e(implode("\n", $client->billingAddressLines()) ?: '—')) !!}</dd>
                <dt>Terms</dt><dd>Net {{ $client->default_terms_days ?? $biz->default_terms_days }}</dd>
                <dt>Pays by</dt><dd>{{ collect(\App\Support\PaymentMethods::forClient($biz, $client))->map(fn ($m) => \App\Support\PaymentMethods::label($m))->implode(', ') ?: 'No methods enabled' }}@unless (is_array($client->payment_methods)) <span class="text-xs text-slate-500">(business defaults)</span>@endunless</dd>
            </dl>
            @if ($client->notes)<p class="mt-3 rounded bg-amber-50 p-2 text-xs text-amber-900"><strong>Private note:</strong> {{ $client->notes }}</p>@endif
        </div>
        <div class="card">
            <div class="card-head"><h2>Contacts</h2></div>
            <div class="card-body space-y-2 text-sm">
                @forelse ($client->contacts as $ct)
                    <div class="border-b border-slate-100 pb-2 last:border-0">
                        <div class="flex items-start justify-between gap-2">
                            <div><div class="font-medium">{{ $ct->name }} @if($ct->title)<span class="text-slate-500">· {{ $ct->title }}</span>@endif</div>
                                <div class="text-slate-500">{{ $ct->email }} {{ $ct->phone }}</div>
                                <div>@if($ct->is_primary_billing)<span class="chip chip-blue">Billing</span>@endif @if($ct->is_signer)<span class="chip chip-violet">Signer</span>@endif</div></div>
                        </div>
                        @if ($ctx->can('clients.manage'))
                        <details class="mt-1" @if($errors->any() && old('contact_id') == $ct->id) open @endif>
                            <summary class="cursor-pointer text-xs text-brand-700">Edit or remove</summary>
                            <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/contacts/{{ $ct->id }}" class="mt-2 space-y-2">
                                @csrf
                                <input type="hidden" name="contact_id" value="{{ $ct->id }}">
                                @include('clients._contact-fields', ['ct' => $ct])
                                <button class="btn btn-sm btn-primary">Save contact</button>
                            </form>
                            <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/contacts/{{ $ct->id }}/delete" class="mt-2" data-confirm="Remove {{ $ct->name }} from this client?">@csrf<button class="btn btn-sm btn-danger">Remove contact</button></form>
                        </details>
                        @endif
                    </div>
                @empty
                    <p class="text-slate-500">No contacts.</p>
                @endforelse
                @if ($ctx->can('clients.manage'))
                <details class="mt-2"><summary class="cursor-pointer text-sm text-brand-700">+ Add contact</summary>
                    <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/contacts" class="mt-2 space-y-2">
                        @csrf
                        @include('clients._contact-fields')
                        <button class="btn btn-sm btn-primary">Add</button>
                    </form>
                </details>
                @endif
            </div>
        </div>
    </div>
    <div class="space-y-4 lg:col-span-2">
        @if ($ctx->can('invoices.view'))
        <div class="card overflow-x-auto"><div class="card-head"><h2>Invoices</h2></div>
            <table class="tbl"><thead><tr><th>Number</th><th>Issued</th><th>Due</th><th class="num">Total</th><th class="num">Balance</th><th>Status</th></tr></thead><tbody>
            @forelse ($invoices as $i)
                <tr><td><a href="{{ $bu }}/invoices/{{ $i->id }}">{{ $i->displayNumber() }}</a></td><td>{{ $i->issue_date?->format('M j, Y') }}</td><td>{{ $i->due_date?->format('M j, Y') }}</td>
                    <td class="num">@money($i->total_cents)</td><td class="num">@money($i->balance_cents)</td><td>@include('partials.invoice-status', ['i' => $i])</td></tr>
            @empty <tr><td colspan="6" class="text-slate-500">No invoices.</td></tr> @endforelse
            </tbody></table></div>
        @endif
        @if ($ctx->can('payments.view'))
        <div class="card overflow-x-auto"><div class="card-head"><h2>Payments</h2></div>
            <table class="tbl"><thead><tr><th>Date</th><th>Method</th><th class="num">Amount</th><th>Status</th></tr></thead><tbody>
            @forelse ($payments as $p)
                <tr><td><a href="{{ $bu }}/payments/{{ $p->id }}">{{ $p->received_date->format('M j, Y') }}</a></td><td>{{ \App\Support\PaymentMethods::label($p->method) }} {{ $p->check_number ? '#'.$p->check_number : '' }}</td><td class="num">@money($p->amount_cents)</td><td>@include('partials.status', ['s' => $p->status])</td></tr>
            @empty <tr><td colspan="4" class="text-slate-500">No payments.</td></tr> @endforelse
            </tbody></table></div>
        @endif
        @if ($expenses && ($expenses['total'] > 0 || $expenses['projects']->isNotEmpty() || $ctx->can('expenses.manage')))
        <div class="card overflow-x-auto">
            <div class="card-head"><h2>Expenses</h2>
                <span class="flex items-center gap-3 text-sm"><span>YTD <strong>@money($expenses['ytd'])</strong> · All time <strong>@money($expenses['total'])</strong></span>
                @if ($ctx->can('expenses.manage'))<a class="btn btn-sm" href="{{ $bu }}/projects/new?client={{ $client->id }}">+ Project</a><a class="btn btn-sm" href="{{ $bu }}/expenses/new?client={{ $client->id }}">+ Expense</a>@endif</span>
            </div>
            @if ($expenses['projects']->isNotEmpty())
                <div class="card-body flex flex-wrap gap-2 pb-0">
                    @foreach ($expenses['projects'] as $p)<a href="{{ $bu }}/projects/{{ $p->id }}" class="chip {{ $p->status === 'open' ? 'chip-blue' : 'chip-gray' }}">{{ $p->name }} · @money((int) $p->expenses_sum_total_cents)</a>@endforeach
                </div>
            @endif
            <table class="tbl"><thead><tr><th>Date</th><th>Vendor</th><th>Description</th><th class="num">Amount</th></tr></thead><tbody>
            @forelse ($expenses['recent'] as $e)
                <tr><td><a href="{{ $bu }}/expenses/{{ $e->id }}">{{ $e->expense_date->format('M j, Y') }}</a></td><td>{{ $e->vendor?->name ?? '—' }}</td>
                    <td>{{ $e->description }} @if($e->project)<span class="chip chip-blue">{{ $e->project->name }}</span>@endif</td><td class="num">@money($e->total_cents)</td></tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">No expenses linked to this client.</td></tr>
            @endforelse
            </tbody></table>
            @if ($expenses['recent']->count() >= 8)<div class="card-body pt-2 text-sm"><a href="{{ $bu }}/expenses?client={{ $client->id }}">All expenses for this client →</a></div>@endif
        </div>
        @endif
        @if ($ctx->can('contracts.view') && $contracts->isNotEmpty())
        <div class="card"><div class="card-head"><h2>Contracts</h2></div><div class="card-body text-sm space-y-1">
            @foreach ($contracts as $c)<div class="flex justify-between"><a href="{{ $bu }}/contracts/{{ $c->id }}">{{ $c->number }} · {{ $c->title }}</a>@include('partials.status', ['s' => $c->status])</div>@endforeach
        </div></div>
        @endif
        @if ($ctx->can('recurring.view') && $schedules->isNotEmpty())
        <div class="card overflow-x-auto"><div class="card-head"><h2>Recurring plans</h2>@if($ctx->can('recurring.manage'))<a class="btn btn-sm" href="{{ $bu }}/recurring/new?client={{ $client->id }}">+ New plan</a>@endif</div>
            <table class="tbl"><thead><tr><th>Plan</th><th>Next invoice</th><th class="num">Annual value</th><th>Status</th></tr></thead><tbody>
            @foreach ($schedules as $s)
                <tr><td><a href="{{ $bu }}/recurring/{{ $s->id }}">{{ $s->name }}</a><div class="text-xs text-slate-500">Every {{ $s->interval > 1 ? $s->interval.' ' : '' }}{{ $s->cadence }}{{ $s->interval > 1 ? 's' : '' }}</div></td>
                    <td>{{ $s->next_run_date?->format('M j, Y') ?? '—' }}</td>
                    <td @class(['num', 'text-slate-400' => $s->status !== 'active'])>@money($revenue['by_schedule'][$s->id] ?? 0)</td>
                    <td>@include('partials.status', ['s' => $s->status])</td></tr>
            @endforeach
            </tbody></table></div>
        @endif
        @if ($ctx->can('invoices.send'))
        @php $w9 = app(\App\Services\Tax\W9Service::class); $w9Missing = $w9->missing($biz); @endphp
        <details id="w9" class="card scroll-mt-4" @if($errors->has('recipients') || request('w9')) open @endif>
            <summary class="card-head cursor-pointer list-none"><h2>Send our W-9</h2><span class="text-xs text-slate-500">{{ $w9Missing ? 'Set up needed' : 'Show' }}</span></summary>
            <div class="card-body space-y-3 text-sm">
            @if ($w9Missing)
                <p class="text-slate-600">Fill in your W-9 details once in <a href="{{ $bu }}/settings#w9">Settings → W-9</a>. Still needed: {{ implode(', ', $w9Missing) }}.</p>
            @else
                <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/w9" class="space-y-2">@csrf
                    @foreach ($client->recipientOptions() as $opt)
                        <label class="flex items-center gap-2"><input class="check" type="checkbox" name="recipient_emails[]" value="{{ $opt['email'] }}" @checked($opt['billing'])> {{ $opt['email'] }} <span class="text-xs text-slate-500">{{ $opt['label'] }}</span></label>
                    @endforeach
                    <div><label class="label" for="w9-to">Other recipients</label><input class="input" id="w9-to" name="recipients" placeholder="ap@client.com" value="{{ old('_doc') === 'coi' ? '' : old('recipients') }}">
                        @error('recipients')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label class="label" for="w9-msg">Message (optional)</label><textarea class="input" id="w9-msg" name="message" rows="2">{{ old('message') }}</textarea></div>
                    <div class="flex flex-wrap gap-2"><button class="btn btn-primary">Email W-9</button><a class="btn" href="{{ $bu }}/clients/{{ $client->id }}/w9">Download PDF</a></div>
                    <p class="hint">Clients get a private link that expires in {{ $w9->settings($biz)['link_ttl_days'] }} days and allows {{ $w9->settings($biz)['max_downloads'] }} downloads. The PDF is generated on demand and never stored.</p>
                </form>
            @endif
            </div>
        </details>
        @php
            $coi = app(\App\Services\Insurance\InsuranceService::class); $coiMissing = $coi->missing($biz); $coiHolder = $coi::holderFor($client);
            $coiIssued = \App\Models\InsuranceCertificate::where('business_id', $biz->id)->where('client_id', $client->id)->latest('id')->limit(10)->get();
        @endphp
        <details id="coi" class="card scroll-mt-4" @if($errors->has('coi_recipients') || old('_doc') === 'coi' || request('coi')) open @endif>
            <summary class="card-head cursor-pointer list-none"><h2>Send certificate of insurance</h2><span class="text-xs text-slate-500">{{ $coiMissing ? 'Set up needed' : ($coiIssued->isNotEmpty() ? $coiIssued->count().' issued' : 'Show') }}</span></summary>
            <div class="card-body space-y-3 text-sm">
            @if ($coiMissing)
                <p class="text-slate-600">Add your agency and policies once in <a href="{{ $bu }}/settings/insurance">Settings → Insurance certificate</a>. Still needed: {{ implode(', ', $coiMissing) }}.</p>
            @else
                <p class="text-slate-600">Certifies: {{ collect($coi->currentPolicies($biz))->map(fn ($p) => $p['label'].' ('.$p['policy_number'].')')->implode(', ') }}. Dated automatically and carries {{ $coi->attestation($biz)['name'] ?? 'your' }}’s attestation.</p>
                <form method="post" action="{{ $bu }}/clients/{{ $client->id }}/coi" class="space-y-2">@csrf
                    <input type="hidden" name="_doc" value="coi">
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div><label class="label" for="coi-holder">Certificate holder</label><input class="input" id="coi-holder" name="holder_name" maxlength="200" value="{{ old('holder_name', $coiHolder['name']) }}"></div>
                        <div><label class="label" for="coi-addr">Holder address</label><textarea class="input" id="coi-addr" name="holder_address" rows="2" maxlength="400">{{ old('holder_address', implode("\n", $coiHolder['address'])) }}</textarea></div>
                    </div>
                    <div><label class="label" for="coi-remarks">Remarks for this holder <span class="font-normal text-slate-500">(optional)</span></label><input class="input" id="coi-remarks" name="remarks" maxlength="1000" value="{{ old('remarks') }}" placeholder="e.g. Re: Master Services Agreement dated Jan 5, 2027"></div>
                    @foreach ($client->recipientOptions() as $opt)
                        <label class="flex items-center gap-2"><input class="check" type="checkbox" name="recipient_emails[]" value="{{ $opt['email'] }}" @checked($opt['billing'])> {{ $opt['email'] }} <span class="text-xs text-slate-500">{{ $opt['label'] }}</span></label>
                    @endforeach
                    <div><label class="label" for="coi-to">Other recipients</label><input class="input" id="coi-to" name="recipients" placeholder="vendor-compliance@client.com" value="{{ old('_doc') === 'coi' ? old('recipients') : '' }}">
                        @error('coi_recipients')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label class="label" for="coi-msg">Message (optional)</label><textarea class="input" id="coi-msg" name="message" rows="2">{{ old('_doc') === 'coi' ? old('message') : '' }}</textarea></div>
                    <div class="flex flex-wrap gap-2"><button class="btn btn-primary">Email certificate</button><button class="btn" formaction="{{ $bu }}/clients/{{ $client->id }}/coi/issue">Issue &amp; download PDF</button></div>
                    <p class="hint">Each certificate gets its own number and verification link and is kept exactly as issued. Email links expire in {{ $coi->settings($biz)['link_ttl_days'] }} days.</p>
                </form>
            @endif
            @if ($coiIssued->isNotEmpty())
                <table class="tbl mt-2"><thead><tr><th>Certificate</th><th>Issued</th><th>Holder</th><th></th></tr></thead><tbody>
                @foreach ($coiIssued as $c)
                    <tr>
                        <td class="font-mono">{{ $c->number }} @if ($c->voided_at)<span class="chip chip-red">Voided</span>@endif</td>
                        <td class="whitespace-nowrap">{{ $c->issued_at->timezone($biz->timezone)->format('M j, Y') }}</td>
                        <td>{{ $c->holder_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            <a class="btn btn-ghost btn-sm" href="{{ $bu }}/insurance-certificates/{{ $c->id }}">PDF</a>
                            <a class="btn btn-ghost btn-sm" href="{{ $c->verifyUrl() }}" target="_blank" rel="noopener">Verify</a>
                            @if (! $c->voided_at)
                                <form method="post" action="{{ $bu }}/insurance-certificates/{{ $c->id }}/void" class="inline" data-confirm="Void {{ $c->number }}? Its links stop working and the verification page will show it as voided.">@csrf
                                    <input type="hidden" name="reason" value="Voided by {{ $ctx->user->name }}"><button class="btn btn-ghost btn-sm text-red-700">Void</button></form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody></table>
            @endif
            </div>
        </details>
        @endif
        @if ($activity->isNotEmpty())
        <div class="card"><div class="card-head"><h2>Activity</h2></div><ul class="card-body space-y-1 text-sm">
            @foreach ($activity as $a)<li><span class="text-slate-500">{{ $a->created_at->timezone($biz->timezone)->format('M j, Y g:ia') }}</span> · {{ $a->action }}</li>@endforeach
        </ul></div>
        @endif
    </div>
</div>
@endsection
