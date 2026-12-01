@extends('layouts.platform')
@php
    $fmt = fn (array $r, string $m) => $r['unit'] === 'mile'
        ? rtrim(rtrim(number_format($r[$m], 2), '0'), '.').'¢/mi'.($r['min_'.$m] ? ' (min $'.number_format($r['min_'.$m] / 100, 2).')' : '')
        : '$'.number_format($r[$m] / 100, 2);
    $ago = fn (?string $iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->diffForHumans() : 'never';
    $checks = $lastSync['sources'] ?? [];
@endphp
@section('title', 'Application settings · Toll rates')
@section('content')
<h1>Toll rates</h1>
<p class="mt-1 text-sm text-slate-600">
    Passenger-car prices used to estimate tolls on mileage trips. Rates with an authority source are checked against the
    authority’s published schedule every week; price changes are added automatically with their effective date. Other rates
    are maintained here — anything not verified in {{ config('tolls.stale_after_days') }} days is flagged on the toll screen.
</p>

<div class="mt-4 card card-body">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2>Automatic checks</h2>
        <form method="post" action="/platform/toll-rates/sync">@csrf<button class="btn">Check authorities now</button></form>
    </div>
    <ul class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
        @foreach ($sources as $key => $s)
            @php($c = $checks[$key] ?? null)
            <li class="flex items-start gap-2">
                <span class="chip {{ ! $c ? 'chip-gray' : ($c['ok'] ? 'chip-green' : 'chip-red') }}">{{ ! $c ? 'Not checked' : ($c['ok'] ? 'OK' : 'Failed') }}</span>
                <span><a href="{{ $s['page'] ?? $s['url'] }}" target="_blank" rel="noopener">{{ $s['label'] }}</a>
                    <span class="block text-xs text-slate-500">
                        @if ($c) Checked {{ $ago($c['at']) }}@if (! $c['ok']) — {{ $c['error'] }}; last success {{ $ago($c['ok_at'] ?? null) }}@elseif (! empty($c['changed'])) — updated {{ implode(', ', $c['changed']) }}@endif
                        @else Runs weekly (finance:toll-rates). @endif
                    </span></span>
            </li>
        @endforeach
    </ul>
</div>

<div class="mt-6 grid gap-4 lg:grid-cols-3">
    <div class="card overflow-x-auto lg:col-span-2">
        <table class="tbl"><thead><tr><th>Rate</th><th class="num">Cash / by mail</th><th class="num">E-ZPass</th><th>Source</th><th>Verified</th></tr></thead><tbody>
        @foreach ($rates as $key => $r)
            <tr>
                <td>{{ $r['label'] }}@if ($r['effective_from'])<div class="text-xs text-slate-500">since {{ \Illuminate\Support\Carbon::parse($r['effective_from'])->format('M j, Y') }}</div>@endif</td>
                <td class="num whitespace-nowrap">{{ $fmt($r, 'cash') }}</td>
                <td class="num whitespace-nowrap">{{ $fmt($r, 'pass') }}</td>
                <td>@if ($r['source'])<span class="chip chip-green" title="{{ $sources[$r['source']]['label'] ?? $r['source'] }} — checked weekly">Auto · {{ $sources[$r['source']]['short'] ?? $r['source'] }}</span>@else<span class="chip chip-gray">Manual</span>@endif</td>
                <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($r['verified'])->format('M Y') }} @if ($r['stale'])<span class="chip chip-amber">Check</span>@endif</td>
            </tr>
        @endforeach
        </tbody></table>
    </div>
    <form method="post" action="/platform/toll-rates" class="card card-body space-y-3">@csrf
        <h2>Set a rate</h2>
        <div><label class="label" for="rate_key">Rate</label><select class="input" id="rate_key" name="rate_key" required>@foreach ($rates as $key => $r)<option value="{{ $key }}" @selected(old('rate_key') === $key)>{{ $r['label'] }} ({{ $r['unit'] === 'mile' ? '¢ per mile' : '$ per crossing' }})</option>@endforeach</select></div>
        <div><label class="label" for="effective_from">Effective from</label><input class="input" type="date" id="effective_from" name="effective_from" required value="{{ old('effective_from', now()->toDateString()) }}"></div>
        <div class="grid grid-cols-2 gap-2">
            <div><label class="label" for="cash">Cash / by mail</label><input class="input" type="number" step="0.01" min="0" max="500" id="cash" name="cash" required value="{{ old('cash') }}"></div>
            <div><label class="label" for="pass">E-ZPass</label><input class="input" type="number" step="0.01" min="0" max="500" id="pass" name="pass" required value="{{ old('pass') }}"></div>
            <div><label class="label" for="min_cash">Min. cash ($)</label><input class="input" type="number" step="0.01" min="0" max="500" id="min_cash" name="min_cash" value="{{ old('min_cash') }}"></div>
            <div><label class="label" for="min_pass">Min. E-ZPass ($)</label><input class="input" type="number" step="0.01" min="0" max="500" id="min_pass" name="min_pass" value="{{ old('min_pass') }}"></div>
        </div>
        <p class="hint">Crossings: dollars per crossing. Turnpikes and parkways: cents per mile, plus an optional minimum charge in dollars.</p>
        <div><label class="label" for="note">Note</label><input class="input" id="note" name="note" maxlength="255" value="{{ old('note') }}" placeholder="e.g. NJTA 2027 schedule"></div>
        <button class="btn btn-primary">Save rate</button>
    </form>
</div>

@if ($history->isNotEmpty())
<div class="card mt-6 overflow-x-auto">
    <div class="card-head"><h2>Rate history</h2></div>
    <table class="tbl"><thead><tr><th>Rate</th><th>Effective from</th><th class="num">Cash / by mail</th><th class="num">E-ZPass</th><th>Source</th><th>Last confirmed</th><th></th></tr></thead><tbody>
    @foreach ($history as $key => $rows)
        @foreach ($rows as $h)
            @php($row = ['unit' => config('tolls.rates')[$key]['unit'] ?? 'crossing', 'cash' => $h->cash_cents, 'pass' => $h->pass_cents, 'min_cash' => $h->min_cash_cents, 'min_pass' => $h->min_pass_cents])
            <tr>
                <td>{{ config('tolls.rates')[$key]['label'] ?? $key }}</td>
                <td>{{ $h->effective_from->format('M j, Y') }}@if ($h->effective_from->isFuture()) <span class="chip chip-blue">Upcoming</span>@endif</td>
                <td class="num">{{ $fmt($row, 'cash') }}</td><td class="num">{{ $fmt($row, 'pass') }}</td>
                <td><span class="chip {{ $h->source === 'manual' ? 'chip-violet' : 'chip-green' }}" @if($h->note) title="{{ $h->note }}" @endif>{{ $h->source }}</span></td>
                <td class="whitespace-nowrap text-sm">{{ $h->checked_at?->format('M j, Y') ?? '—' }}</td>
                <td class="text-right"><form method="post" action="/platform/toll-rates/{{ $h->id }}/delete" data-confirm="Remove this rate? Estimates fall back to the previous rate.">@csrf<button class="btn btn-ghost btn-sm">Remove</button></form></td>
            </tr>
        @endforeach
    @endforeach
    </tbody></table>
</div>
@endif
@endsection
