@php
    $money = fn ($c) => $c === null ? '' : '$'.number_format($c / 100, (int) $c % 100 ? 2 : 0);
    $date = fn (?string $d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('m/d/Y') : '';
    $lines = fn (?string $t) => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $t))));
    $letter = fn (array $p) => $insurers[mb_strtolower($p['insurer'].'|'.$p['naic'])]['letter'] ?? '';
    $issued = \Illuminate\Support\Carbon::parse($d['date']);
    $bases = \App\Services\Insurance\InsuranceService::BASES;
    $att = $d['attestation'] ?? null;
    $yn = fn ($v) => $v ? 'Y' : 'N';
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
    @page { margin: 34px 36px 40px 36px; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 8.5px; color: #111; line-height: 1.3; }
    table { border-collapse: collapse; width: 100%; }
    td, th { vertical-align: top; }
    .box { border: 1px solid #222; }
    .lab { font-size: 7px; font-weight: bold; text-transform: uppercase; letter-spacing: .4px; color: #333; }
    .head td { padding: 0; }
    .title { font-size: 17px; font-weight: bold; letter-spacing: .5px; }
    .subtitle { font-size: 9.5px; color: #444; margin-top: 2px; }
    .meta td { border: 1px solid #222; padding: 3px 6px; font-size: 9px; }
    .meta .lab { display: block; }
    .notice { margin-top: 8px; padding: 5px 7px; border: 1px solid #222; background: #f3f4f6; font-size: 7.6px; font-weight: bold; text-align: justify; }
    .cols td.cell { border: 1px solid #222; padding: 4px 7px 6px 7px; width: 50%; }
    .val { font-size: 9.5px; margin-top: 2px; }
    .section { margin-top: 8px; }
    .bar { background: #111; color: #fff; font-weight: bold; font-size: 8.5px; padding: 3px 7px; letter-spacing: .4px; }
    .grid th { background: #e5e7eb; border: 1px solid #222; font-size: 7px; text-transform: uppercase; padding: 3px 4px; text-align: left; }
    .grid td { border: 1px solid #222; padding: 4px; font-size: 8.5px; }
    .c { text-align: center; } .r { text-align: right; }
    .limits td { border: none; padding: 0 0 1px 0; font-size: 8.5px; }
    .note { font-size: 7.5px; font-style: italic; color: #444; margin-top: 2px; }
    .desc { border: 1px solid #222; border-top: none; padding: 5px 7px; min-height: 40px; font-size: 9px; }
    .sig { height: 38px; }
    .sigimg { max-height: 36px; max-width: 230px; }
    .typed { font-family: "DejaVu Serif", serif; font-style: italic; font-size: 16px; }
    .foot { margin-top: 10px; font-size: 7.5px; color: #333; border-top: 1px solid #999; padding-top: 4px; }
    .mono { font-family: "DejaVu Sans Mono", monospace; }
    .wm { position: fixed; top: 330px; left: 60px; font-size: 110px; color: rgba(200, 30, 30, .12); transform: rotate(-30deg); font-weight: bold; }
</style></head><body>
@if ($preview)<div class="wm">PREVIEW</div>@endif

<table class="head"><tr>
    <td style="width: 64%;">
        <div class="title">CERTIFICATE OF INSURANCE</div>
        <div class="subtitle">Evidence of Coverage · issued by the insured</div>
    </td>
    <td style="width: 36%;">
        <table class="meta">
            <tr><td><span class="lab">Date issued</span>{{ $issued->format('m/d/Y') }}</td><td><span class="lab">Certificate no.</span>{{ $c->number }}</td></tr>
        </table>
    </td>
</tr></table>

<div class="notice">
    This certificate is issued by the insured named below as a matter of information only and is supported by the insured’s attestation below — it is not issued or signed by
    the insurers or their authorized representatives. It confers no rights upon the certificate holder and does not amend, extend or alter the coverage afforded by the policies
    listed, which remain subject to all of their terms, exclusions and conditions. Limits shown may have been reduced by paid claims. If the certificate holder is an additional insured
    or subrogation is waived, the policy must be endorsed accordingly. To confirm coverage, contact the producer named below.
</div>

<table class="cols section"><tr>
    <td class="cell">
        <div class="lab">Producer (insurance agency)</div>
        <div class="val"><strong>{{ $d['producer']['name'] }}</strong>@foreach ($lines($d['producer']['address']) as $l)<br>{{ $l }}@endforeach</div>
        <div style="margin-top: 3px;">
            @if ($d['producer']['contact'])<span class="lab">Contact</span> {{ $d['producer']['contact'] }}<br>@endif
            @if ($d['producer']['phone'])<span class="lab">Phone</span> {{ $d['producer']['phone'] }}@endif
            @if ($d['producer']['fax'] ?? null)&nbsp;&nbsp;<span class="lab">Fax</span> {{ $d['producer']['fax'] }}@endif
            @if ($d['producer']['email'])&nbsp;&nbsp;<span class="lab">Email</span> {{ $d['producer']['email'] }}@endif
        </div>
    </td>
    <td class="cell">
        <div class="lab">Insured</div>
        <div class="val"><strong>{{ $d['insured']['name'] }}</strong>@foreach ($lines($d['insured']['address']) as $l)<br>{{ $l }}@endforeach</div>
    </td>
</tr></table>

<div class="section">
    <div class="bar">INSURERS AFFORDING COVERAGE</div>
    <table class="grid">
        <tr><th style="width: 8%;" class="c">Ins.</th><th>Insurer</th><th style="width: 14%;">NAIC #</th></tr>
        @foreach ($insurers as $i)<tr><td class="c"><strong>{{ $i['letter'] }}</strong></td><td>{{ $i['name'] }}</td><td>{{ $i['naic'] }}</td></tr>@endforeach
    </table>
</div>

<div class="section">
    <div class="bar">COVERAGES</div>
    <table class="grid">
        <tr><th style="width: 5%;" class="c">Ins.</th><th style="width: 25%;">Type of insurance</th><th style="width: 5%;" class="c">Addl insd</th><th style="width: 5%;" class="c">Subr wvd</th><th style="width: 14%;">Policy number</th><th style="width: 9%;" class="c">Effective</th><th style="width: 9%;" class="c">Expiration</th><th>Limits</th></tr>
        @foreach ($d['policies'] as $p)
            <tr>
                <td class="c"><strong>{{ $letter($p) }}</strong></td>
                <td><strong>{{ $p['label'] }}</strong>@if ($p['basis'])<br>{{ $bases[$p['basis']] ?? '' }}@endif
                    @if ($p['notes'])<div class="note">{{ $p['notes'] }}</div>@endif
                    @php $terms = array_filter([
                        ! empty($p['coverage_form']) ? 'Form: '.$p['coverage_form'] : null,
                        ! empty($p['retroactive_date']) ? 'Retro date '.$date($p['retroactive_date']) : null,
                        isset($p['retention']) && $p['retention'] !== null ? 'Retention '.$money($p['retention']) : null,
                        ! empty($p['defense_within_limits']) ? 'Defense within limits' : null,
                        ! empty($p['insured_services']) ? 'Services: '.$p['insured_services'] : null,
                    ]); @endphp
                    @if ($terms)<div class="note" style="font-style: normal;">{{ implode(' · ', $terms) }}</div>@endif</td>
                <td class="c">{{ $yn($p['additional_insured'] ?? false) }}</td>
                <td class="c">{{ $yn($p['subrogation_waived'] ?? false) }}</td>
                <td class="mono">{{ $p['policy_number'] }}</td>
                <td class="c">{{ $date($p['effective']) }}</td>
                <td class="c">{{ $date($p['expiration']) }}</td>
                <td><table class="limits">@foreach ($p['limits'] as $l)<tr><td>{{ $l['label'] }}</td><td class="r"><strong>{{ $money($l['amount']) }}</strong></td></tr>@endforeach</table></td>
            </tr>
        @endforeach
    </table>
</div>

<div class="section">
    <div class="bar">DESCRIPTION OF OPERATIONS / REMARKS</div>
    <div class="desc">@foreach ($lines($d['description']) as $l){{ $l }}<br>@endforeach</div>
</div>

<table class="cols section"><tr>
    <td class="cell">
        <div class="lab">Certificate holder</div>
        <div class="val" style="min-height: 52px;"><strong>{{ $c->holder_name }}</strong>@foreach ($lines($c->holder_address) as $l)<br>{{ $l }}@endforeach</div>
    </td>
    <td class="cell">
        <div class="lab">Cancellation</div>
        <div style="margin-top: 2px; font-weight: bold; font-size: 8px;">{{ $d['cancellation'] }}</div>
    </td>
</tr></table>

<div class="section">
    <div class="bar">ATTESTATION OF THE INSURED</div>
    <table class="cols"><tr><td class="cell" style="border-top: none;" colspan="2">
        @if ($att)
            <div style="font-size: 8.8px; text-align: justify;">{{ $att['text'] }}</div>
            <table style="margin-top: 6px;"><tr>
                <td style="width: 55%;">
                    <div class="sig">@if ($signature)<img class="sigimg" src="{{ $signature }}" alt="">@else<span class="typed">/s/ {{ $att['name'] }}</span>@endif</div>
                    <div style="border-top: 1px solid #222; padding-top: 2px;"><strong>{{ $att['name'] }}</strong>{{ $att['title'] ? ', '.$att['title'] : '' }} · {{ $d['insured']['name'] }}</div>
                </td>
                <td style="width: 45%; padding-left: 12px;">
                    <div class="lab">Attested</div>
                    <div class="val">{{ \Illuminate\Support\Carbon::parse($att['at'])->timezone($b->timezone ?: 'America/New_York')->format('F j, Y') }}</div>
                    <div style="margin-top: 2px;">Electronically by {{ $att['email'] }}.<br>Certificate issued and dated {{ $issued->format('F j, Y') }}.</div>
                </td>
            </tr></table>
        @else
            <div class="val" style="color: #b91c1c;"><strong>Not yet attested.</strong> {{ $preview ? 'Confirm the attestation in your insurance settings before issuing certificates.' : '' }}</div>
        @endif
        @php $decs = collect($d['policies'])->filter(fn ($p) => ! empty($p['declarations']['issued']) || ! empty($p['declarations']['sha256']))->unique('policy_number'); @endphp
        @if ($decs->isNotEmpty())
            <div class="note" style="margin-top: 5px; font-style: normal;">Policy declarations on file: @foreach ($decs as $p){{ $loop->first ? '' : '; ' }}{{ $p['policy_number'] }}{{ ! empty($p['declarations']['issued']) ? ' issued '.$date($p['declarations']['issued']) : '' }}{{ ! empty($p['declarations']['sha256']) ? ' (SHA-256 '.substr($p['declarations']['sha256'], 0, 16).'…)' : '' }}@endforeach, available from the insured on request.</div>
        @endif
        @if (! empty($d['evidence']))
            <div class="note" style="margin-top: 5px; font-style: normal;">Supporting evidence on file: certificate of liability insurance issued by {{ $d['evidence']['producer'] ?: 'the producer' }}{{ ! empty($d['evidence']['date']) ? ' dated '.$date($d['evidence']['date']) : '' }}{{ ! empty($d['evidence']['sha256']) ? ' (SHA-256 '.substr($d['evidence']['sha256'], 0, 16).'…)' : '' }}, available from the insured on request.</div>
        @endif
    </td></tr></table>
</div>

<div class="foot">
    <strong>Verify this certificate:</strong> <span class="mono">{{ $preview ? url('/verify/coi/…') : $c->verifyUrl() }}</span> · code <span class="mono">{{ $c->verify_code }}</span>.
    The verification page shows who it was issued to, the coverage certified, and whether it has since been voided. Issued by {{ $d['insured']['name'] }} on {{ $issued->format('F j, Y') }}.
</div>
</body></html>
