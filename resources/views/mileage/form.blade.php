@extends('layouts.app')
@php
    $val = fn (string $k, $default = null) => old($k, $trip ? ($trip->{$k} instanceof \DateTimeInterface ? $trip->{$k}->toDateString() : $trip->{$k}) : ($preset[$k] ?? $default));
    $billable = old('billable', $trip?->expense?->lines()->where('billable', true)->exists());
@endphp
@section('title', $trip ? 'Edit trip' : 'New trip')
@section('content')
@include('expenses._tabs', ['active' => 'mileage'])
<h1>{{ $trip ? 'Edit trip' : 'Record a business trip' }}</h1>
<form method="post" action="{{ $bu }}/mileage{{ $trip ? '/'.$trip->id : '' }}" class="mt-4 grid max-w-3xl gap-4" data-mileage-rates="{{ json_encode($rates) }}"
    @if ($routing) data-mileage-route data-places-url="{{ $bu }}/mileage/places" data-route-url="{{ $bu }}/mileage/route" data-toll-pass="{{ $tollPass }}" @endif>@csrf
    <div class="card card-body grid gap-4 sm:grid-cols-2">
        <div><label class="label" for="trip_date">Date</label><input class="input" type="date" id="trip_date" name="trip_date" required value="{{ $val('trip_date', $biz->localToday()->toDateString()) }}"></div>
        <div><label class="label" for="purpose">Business purpose</label><input class="input" id="purpose" name="purpose" required maxlength="255" value="{{ $val('purpose') }}" placeholder="e.g. Client meeting at Mavericks Group"></div>
        @foreach (['from_location' => 'From', 'to_location' => 'To'] as $f => $label)
            <div class="ac">
                <label class="label" for="{{ $f }}">{{ $label }}</label>
                <input class="input" id="{{ $f }}" name="{{ $f }}" maxlength="200" value="{{ $val($f) }}" autocomplete="off"
                    @if ($routing) data-place-input role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="{{ $f }}-list" placeholder="Search an address, client or saved place" @endif>
                @if ($routing)<ul class="ac-list" id="{{ $f }}-list" role="listbox" aria-label="{{ $label }} suggestions" hidden></ul>@endif
            </div>
        @endforeach
        @if ($routing)
            <div class="sm:col-span-2 -mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-sm" data-route-box>
                <span class="text-slate-500" data-route-status aria-live="polite">Pick both places to calculate the driving distance.</span>
                <button type="button" class="btn btn-sm" data-tolls-open hidden>Auto add and link tolls</button>
            </div>
        @endif
        <div><label class="label" for="miles">Miles (one way)</label><input class="input" type="number" step="0.1" min="0.1" max="5000" id="miles" name="miles" required value="{{ $val('miles') }}"></div>
        <div class="flex items-end pb-2"><label class="flex items-center gap-2 text-sm"><input type="hidden" name="round_trip" value="0"><input type="checkbox" class="check" name="round_trip" value="1" @checked($val('round_trip'))> Round trip (doubles the miles)</label></div>
        <div class="sm:col-span-2 rounded-lg bg-slate-50 p-3 text-sm" aria-live="polite"><strong>Deduction:</strong> <span data-mileage-quote>—</span></div>
        <div class="sm:col-span-2 rounded-lg border border-slate-200 p-3 text-sm" data-tolls-summary @if (! $tollExpense) hidden @endif>
            <input type="hidden" name="tolls_action" value="" data-tolls-action disabled>
            <div data-tolls-fields></div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div data-tolls-text>
                    @if ($tollExpense)
                        <strong>Linked tolls:</strong> <a href="{{ $bu }}/expenses/{{ $tollExpense->id }}">@money($tollExpense->total_cents)</a>
                        <span class="text-slate-500">— {{ $tollExpense->lines->pluck('description')->implode(', ') }}</span>
                    @endif
                </div>
                <div class="flex items-center gap-2">
                    @if ($routing)<button type="button" class="btn btn-ghost btn-sm" data-tolls-open>{{ $tollExpense ? 'Recalculate' : 'Change' }}</button>@endif
                    @if ($tollExpense)
                        <label class="flex items-center gap-1.5 text-sm" data-tolls-remove-wrap><input type="checkbox" class="check" name="tolls_action" value="remove" data-tolls-remove> Remove linked tolls</label>
                    @else
                        <button type="button" class="btn btn-ghost btn-sm" data-tolls-clear>Remove</button>
                    @endif
                </div>
            </div>
        </div>
        <div><label class="label" for="vehicle">Vehicle</label><input class="input" id="vehicle" name="vehicle" maxlength="80" list="vehicles" value="{{ $val('vehicle') }}"><datalist id="vehicles">@foreach ($vehicles as $v)<option value="{{ $v }}">@endforeach</datalist></div>
        <div><label class="label" for="payment_account_id">Reimbursed through</label><select class="input" id="payment_account_id" name="payment_account_id">@foreach ($funding as $a)<option value="{{ $a->id }}" @selected(old('payment_account_id', $trip?->expense?->payment_account_id ?? $ownerAccount) == $a->id)>{{ $a->name }}{{ $a->system_key === 'owner_contributions' ? ' (personal vehicle — default)' : '' }}</option>@endforeach</select>
            <p class="hint">Personal vehicle mileage is recorded as an owner contribution.</p></div>
        <div><label class="label" for="client_id">Client</label><select class="input" id="client_id" name="client_id"><option value="">General business</option>@foreach ($clients as $c)<option value="{{ $c->id }}" @selected($val('client_id') == $c->id)>{{ $c->display_name }}</option>@endforeach</select></div>
        <div><label class="label" for="project_id">Project / trip</label><select class="input" id="project_id" name="project_id" data-project-select="#client_id"><option value="">—</option>@foreach ($projects as $p)<option value="{{ $p->id }}" data-client="{{ $p->client_id }}" @selected($val('project_id') == $p->id)>{{ $p->label() }}</option>@endforeach</select></div>
        <div class="sm:col-span-2"><label class="flex items-center gap-2 text-sm"><input type="hidden" name="billable" value="0"><input type="checkbox" class="check" name="billable" value="1" @checked($billable)> Billable to the client</label></div>
        <div class="sm:col-span-2"><label class="label" for="notes">Notes</label><textarea class="input" id="notes" name="notes" rows="2">{{ $val('notes') }}</textarea></div>
    </div>
    <div class="flex gap-2"><button class="btn btn-primary">{{ $trip ? 'Save trip' : 'Record trip' }}</button><a class="btn" href="{{ $bu }}/mileage">Cancel</a></div>
    @if ($routing)
        <script type="application/json" id="mileage-places">@json($places)</script>
        <dialog id="toll-dialog" class="modal max-w-3xl" aria-labelledby="toll-dialog-title">
            <div class="modal-head">
                <div class="min-w-0">
                    <h2 id="toll-dialog-title">Tolls along the way</h2>
                    <p class="text-sm text-slate-500" data-toll-subtitle>Choose the route you drove. Amounts are estimates — edit any toll to match your statement.</p>
                </div>
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-close aria-label="Close">
                    <svg aria-hidden="true" viewBox="0 0 20 20" class="h-5 w-5 fill-current"><path d="M5.3 5.3a1 1 0 0 1 1.4 0L10 8.6l3.3-3.3a1 1 0 1 1 1.4 1.4L11.4 10l3.3 3.3a1 1 0 0 1-1.4 1.4L10 11.4l-3.3 3.3a1 1 0 0 1-1.4-1.4L8.6 10 5.3 6.7a1 1 0 0 1 0-1.4Z"/></svg>
                </button>
            </div>
            <div class="modal-body space-y-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <span class="label">Paid with</span>
                        <div class="seg">
                            @foreach (['cash' => 'Cash / toll-by-mail', 'pass' => 'E-ZPass'] as $k => $l)
                                <label class="seg-item cursor-pointer has-[:checked]:bg-white has-[:checked]:text-slate-900 has-[:checked]:shadow-sm"><input class="sr-only" type="radio" name="_toll_pass" value="{{ $k }}" form="toll-none" @checked($tollPass === $k)>{{ $l }}</label>
                            @endforeach
                        </div>
                    </div>
                    <div><label class="label" for="toll-account">Paid from</label><select class="input" id="toll-account" data-toll-account>@foreach ($funding as $a)<option value="{{ $a->id }}" @selected(($tollExpense?->payment_account_id ?? old('payment_account_id', $trip?->expense?->payment_account_id ?? $ownerAccount)) == $a->id)>{{ $a->name }}</option>@endforeach</select></div>
                </div>
                <fieldset>
                    <legend class="label">Toll scenarios</legend>
                    <div class="pay grid gap-2" data-toll-scenarios role="radiogroup"></div>
                </fieldset>
                <div class="overflow-x-auto rounded-lg border border-slate-200">
                    <table class="tbl"><thead><tr><th>Toll</th><th class="num">Times</th><th class="num">Each</th><th class="num">Amount</th></tr></thead>
                        <tbody data-toll-items></tbody>
                        <tfoot><tr><th colspan="3">Total tolls <span class="font-normal text-slate-500" data-toll-trip></span></th><th class="num" data-toll-total>$0.00</th></tr></tfoot>
                    </table>
                </div>
                <p class="hint">Tolls are deductible in addition to the IRS mileage rate. They’re recorded as a separate “Vehicle Tolls &amp; Parking” expense linked to this trip.</p>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn" data-dialog-close>Skip tolls</button>
                <button type="button" class="btn btn-primary" data-toll-apply>Add &amp; link tolls</button>
            </div>
        </dialog>
    @endif
</form>
@if ($trip)
    <form method="post" action="{{ $bu }}/mileage/{{ $trip->id }}/delete" class="mt-6" data-confirm="Delete this trip? Its expense will be voided with a reversing entry.">@csrf<button class="btn btn-danger btn-sm">Delete trip</button></form>
@endif
@endsection
