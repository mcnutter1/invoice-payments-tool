@extends('layouts.public', ['accent' => $accent ?? null])
@section('title', $cert ? 'Verify certificate '.$cert->number : 'Certificate not found')
@section('content')
@if (! $cert)
    <div class="card card-body text-center">
        <h1>Certificate not found</h1>
        <p class="mt-2 text-sm text-slate-600">No certificate matches this verification code. Check the code printed at the bottom of the certificate, or contact the business that issued it.</p>
    </div>
@else
    @php
        $tone = ['valid' => 'alert-ok', 'expired' => 'alert-warn', 'void' => 'alert-err'][$status['state']] ?? 'alert-info';
        $money = fn ($c) => $c === null ? '' : '$'.number_format($c / 100, $c % 100 ? 2 : 0);
        $fmt = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : '';
    @endphp
    <div class="card card-body">
        <div class="flex items-center gap-3">
            @if ($logo)<img src="{{ $logo }}" alt="" class="max-h-10">@endif
            <div><h1>Certificate of insurance {{ $cert->number }}</h1><p class="text-sm text-slate-600">Issued by {{ $business->name() }}</p></div>
        </div>
        <div class="alert {{ $tone }} mt-4"><strong>{{ $status['label'] }}.</strong> {{ $status['note'] }}</div>
        <dl class="dl mt-4 text-sm">
            <dt>Issued</dt><dd>{{ $cert->issued_at->timezone($business->timezone)->format('F j, Y g:i A T') }}</dd>
            <dt>Insured</dt><dd>{{ $cert->data['insured']['name'] ?? $business->name() }}</dd>
            <dt>Certificate holder</dt><dd>{{ $cert->holder_name }}</dd>
            <dt>Producer</dt><dd>{{ $cert->data['producer']['name'] ?? '' }}@if (! empty($cert->data['producer']['phone'])) · {{ $cert->data['producer']['phone'] }}@endif @if (! empty($cert->data['producer']['email'])) · {{ $cert->data['producer']['email'] }}@endif</dd>
            @if ($att = $cert->data['attestation'] ?? null)
                <dt>Attested by</dt><dd>{{ $att['name'] }}{{ $att['title'] ? ', '.$att['title'] : '' }} on {{ \Illuminate\Support\Carbon::parse($att['at'])->timezone($business->timezone)->format('F j, Y') }}
                    <div class="mt-1 text-xs italic text-slate-600">“{{ $att['text'] }}”</div></dd>
            @endif
            @if ($ev = $cert->data['evidence'] ?? null)<dt>Supporting evidence</dt><dd>Carrier certificate from {{ $ev['producer'] ?: 'the producer' }}{{ ! empty($ev['date']) ? ' dated '.\Illuminate\Support\Carbon::parse($ev['date'])->format('M j, Y') : '' }} on file with the insured</dd>@endif
            @if ($cert->sha256)<dt>PDF fingerprint</dt><dd class="break-all font-mono text-xs">SHA-256 {{ $cert->sha256 }}</dd>@endif
        </dl>
        <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
            <table class="tbl"><thead><tr><th>Coverage</th><th>Insurer</th><th>Policy</th><th>Period</th><th class="num">Limits</th></tr></thead><tbody>
            @foreach ($cert->data['policies'] ?? [] as $p)
                <tr>
                    <td>{{ $p['label'] }}
                        @php $terms = array_filter([! empty($p['retroactive_date']) ? 'Retro date '.$fmt($p['retroactive_date']) : null, isset($p['retention']) && $p['retention'] !== null ? 'Retention '.$money($p['retention']) : null, ! empty($p['insured_services']) ? $p['insured_services'] : null]); @endphp
                        @if ($terms)<div class="text-xs text-slate-500">{{ implode(' · ', $terms) }}</div>@endif</td>
                    <td>{{ $p['insurer'] }}@if ($p['naic'])<div class="text-xs text-slate-500">NAIC {{ $p['naic'] }}</div>@endif</td>
                    <td class="font-mono text-sm">{{ $p['policy_number'] }}</td>
                    <td class="whitespace-nowrap">{{ $fmt($p['effective']) }} – {{ $fmt($p['expiration']) }}</td>
                    <td class="num">@foreach ($p['limits'] as $l)<div>{{ $l['label'] }} {{ $money($l['amount']) }}</div>@endforeach</td>
                </tr>
            @endforeach
            </tbody></table>
        </div>
        <p class="hint mt-4">A genuine copy of this certificate has the same certificate number and, if unmodified, the SHA-256 fingerprint above. This page confirms what {{ $business->name() }} certified; it is not issued by the insurer. To confirm the policies themselves, contact the producer.</p>
    </div>
@endif
@endsection
