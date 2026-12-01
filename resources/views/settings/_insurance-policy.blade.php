@php
    $p ??= ['type' => 'professional', 'label' => '', 'insurer' => '', 'naic' => '', 'policy_number' => '', 'basis' => 'claims_made', 'effective' => '', 'expiration' => '', 'limits' => [], 'notes' => '', 'coverage_form' => '', 'retroactive_date' => '', 'insured_services' => '', 'retention' => null, 'premium' => null, 'defense_within_limits' => false, 'declarations' => null];
    $old = fn (string $f, $default = '') => old("policies.$i.$f", $default);
    $today = $biz->localToday()->toDateString();
    $state = ! $p['policy_number'] ? null : (($p['expiration'] ?? '') <= $today ? ['Expired', 'chip-red'] : (($p['effective'] ?? '') > $today ? ['Starts '.\Illuminate\Support\Carbon::parse($p['effective'])->format('M j, Y'), 'chip-blue'] : ['In force', 'chip-green']));
    $types = \App\Services\Insurance\InsuranceService::COVERAGE_TYPES;
    $label = $p['label'] === ($types[$p['type']] ?? null) ? '' : $p['label'];
    $money = fn ($c) => $c !== null ? number_format($c / 100, $c % 100 ? 2 : 0) : '';
    $decJson = $old('declarations', ! empty($p['declarations']) ? json_encode($p['declarations']) : '');
    $dec = app(\App\Services\Insurance\InsuranceService::class)->normalizeDeclarations($decJson);
@endphp
<div class="rounded-lg border border-slate-200 p-4" data-repeater-item>
    <div class="mb-3 flex items-center justify-between gap-2">
        <div class="flex items-center gap-2 text-sm font-semibold">Policy @if ($state)<span class="chip {{ $state[1] }}">{{ $state[0] }}</span>@endif</div>
        <button type="button" class="btn btn-ghost btn-sm" data-repeater-remove>Remove</button>
    </div>
    <div class="grid gap-3 sm:grid-cols-6">
        <div class="sm:col-span-3"><label class="label">Coverage</label>
            <select class="input" name="policies[{{ $i }}][type]" data-coverage-type>@foreach ($types as $k => $v)<option value="{{ $k }}" @selected($old('type', $p['type']) === $k)>{{ $v }}</option>@endforeach</select></div>
        <div class="sm:col-span-3"><label class="label">Name on certificate <span class="font-normal text-slate-500">(optional)</span></label>
            <input class="input" name="policies[{{ $i }}][label]" value="{{ $old('label', $label) }}" maxlength="120" placeholder="Uses the coverage name"></div>
        <div class="sm:col-span-4"><label class="label">Insurance company</label><input class="input" name="policies[{{ $i }}][insurer]" value="{{ $old('insurer', $p['insurer']) }}" maxlength="200" required placeholder="e.g. Berkshire Hathaway Direct Insurance Company"></div>
        <div class="sm:col-span-2"><label class="label">NAIC #</label><input class="input" name="policies[{{ $i }}][naic]" value="{{ $old('naic', $p['naic']) }}" maxlength="10" inputmode="numeric"></div>
        <div class="sm:col-span-2"><label class="label">Policy number</label><input class="input font-mono" name="policies[{{ $i }}][policy_number]" value="{{ $old('policy_number', $p['policy_number']) }}" maxlength="60" required></div>
        <div class="sm:col-span-2"><label class="label">Basis</label>
            <select class="input" name="policies[{{ $i }}][basis]">@foreach (\App\Services\Insurance\InsuranceService::BASES as $k => $v)<option value="{{ $k }}" @selected($old('basis', $p['basis']) === $k)>{{ $k === '' ? 'Not shown' : $v }}</option>@endforeach</select></div>
        <div><label class="label">Effective</label><input class="input" type="date" name="policies[{{ $i }}][effective]" value="{{ $old('effective', $p['effective']) }}" required></div>
        <div><label class="label">Expiration</label><input class="input" type="date" name="policies[{{ $i }}][expiration]" value="{{ $old('expiration', $p['expiration']) }}" required>
            @error("policies.$i.expiration")<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
        <div class="sm:col-span-6">
            <span class="label">Limits</span>
            <div class="grid gap-2 sm:grid-cols-2">
                @for ($j = 0; $j < 4; $j++)
                    @php $l = $p['limits'][$j] ?? ['label' => '', 'amount' => null]; @endphp
                    <div class="flex gap-2">
                        <input class="input flex-1" name="policies[{{ $i }}][limits][{{ $j }}][label]" value="{{ old("policies.$i.limits.$j.label", $l['label']) }}" maxlength="80" placeholder="e.g. Each claim" aria-label="Limit {{ $j + 1 }} description" data-limit-label>
                        <div class="relative w-40"><span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-500">$</span>
                            <input class="input pl-7 text-right tabular-nums" name="policies[{{ $i }}][limits][{{ $j }}][amount]" value="{{ old("policies.$i.limits.$j.amount", $l['amount'] !== null ? number_format($l['amount'] / 100, $l['amount'] % 100 ? 2 : 0) : '') }}" inputmode="decimal" placeholder="1,000,000" aria-label="Limit {{ $j + 1 }} amount"></div>
                    </div>
                @endfor
            </div>
            @error("policies.$i.limits.*")<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-6"><label class="label">Notes on the certificate <span class="font-normal text-slate-500">(optional)</span></label>
            <input class="input" name="policies[{{ $i }}][notes]" value="{{ $old('notes', $p['notes']) }}" maxlength="300" placeholder="e.g. Cyber liability is a $250,000 sub-limit of policy N8PL063884"></div>
        <details class="rounded-lg bg-slate-50 p-3 sm:col-span-6" @if ($p['retroactive_date'] || $p['retention'] !== null || $dec || old("policies.$i.retroactive_date")) open @endif>
            <summary class="cursor-pointer text-sm font-semibold">Declarations page details
                @if ($dec)<span class="chip chip-blue ml-1">From declarations{{ $dec['issued'] ? ' issued '.\Illuminate\Support\Carbon::parse($dec['issued'])->format('M j, Y') : '' }}</span>@endif</summary>
            <input type="hidden" name="policies[{{ $i }}][declarations]" value="{{ $decJson }}">
            <div class="mt-3 grid gap-3 sm:grid-cols-6">
                <div class="sm:col-span-3"><label class="label">Coverage form</label><input class="input" name="policies[{{ $i }}][coverage_form]" value="{{ $old('coverage_form', $p['coverage_form']) }}" maxlength="120" placeholder="e.g. Miscellaneous Professional Liability"></div>
                <div class="sm:col-span-3"><label class="label">Insured services / operations</label><input class="input" name="policies[{{ $i }}][insured_services]" value="{{ $old('insured_services', $p['insured_services']) }}" maxlength="300" placeholder="e.g. IT Consulting"></div>
                <div class="sm:col-span-2"><label class="label">Retroactive date</label><input class="input" type="date" name="policies[{{ $i }}][retroactive_date]" value="{{ $old('retroactive_date', $p['retroactive_date']) }}"></div>
                <div class="sm:col-span-2"><label class="label">Retention / deductible</label>
                    <div class="relative"><span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-500">$</span><input class="input pl-7 text-right tabular-nums" name="policies[{{ $i }}][retention]" value="{{ $old('retention', $money($p['retention'])) }}" inputmode="decimal" placeholder="1,000"></div>
                    @error("policies.$i.retention")<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><label class="label">Annual premium <span class="font-normal text-slate-500">(private)</span></label>
                    <div class="relative"><span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-500">$</span><input class="input pl-7 text-right tabular-nums" name="policies[{{ $i }}][premium]" value="{{ $old('premium', $money($p['premium'])) }}" inputmode="decimal"></div>
                    @error("policies.$i.premium")<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <label class="flex items-center gap-2 text-sm sm:col-span-6"><input type="hidden" name="policies[{{ $i }}][defense_within_limits]" value="0"><input class="check" type="checkbox" name="policies[{{ $i }}][defense_within_limits]" value="1" @checked($old('defense_within_limits', $p['defense_within_limits'] ?? false))> Defense costs are within (reduce) the limits</label>
                <p class="hint sm:col-span-6">Retroactive date, retention, services and defense terms print on certificates. The premium is for your records only and is never shown to clients.</p>
            </div>
            @if ($dec)
                <div class="mt-3 grid gap-3 border-t border-slate-200 pt-3 text-sm lg:grid-cols-3">
                    <div>
                        <div class="label">Declarations on file</div>
                        @if ($dec['document_id'])<a href="{{ $bu }}/settings/insurance/declarations/{{ $dec['document_id'] }}" target="_blank" rel="noopener">{{ $dec['name'] ?: 'Declarations PDF' }}</a>@else<span class="text-slate-500">Details only (PDF not kept)</span>@endif
                        <dl class="mt-1 space-y-0.5 text-slate-600">
                            @if ($dec['issued'])<div>Issued {{ \Illuminate\Support\Carbon::parse($dec['issued'])->format('M j, Y') }}</div>@endif
                            @if ($dec['renewal_of'])<div>Renewal of: {{ $dec['renewal_of'] }}</div>@endif
                            @if ($dec['cancellation_penalty'])<div>Short-rate cancellation penalty {{ $dec['cancellation_penalty'] }}</div>@endif
                        </dl>
                        @if ($dec['sub_limits'])
                            <div class="label mt-2">Policy sub-limits</div>
                            <ul class="text-slate-600">@foreach ($dec['sub_limits'] as $l)<li>{{ $l['label'] }} — ${{ $money($l['amount']) }}@if ($l['note']) <span class="text-slate-500">({{ $l['note'] }})</span>@endif</li>@endforeach</ul>
                        @endif
                        @if ($dec['erp'])
                            <div class="label mt-2">Extended reporting period options</div>
                            <div class="text-slate-600">{{ collect($dec['erp'])->map(fn ($e) => $e['term'].' '.rtrim(rtrim(number_format($e['percent'], 1), '0'), '.').'%')->implode(' · ') }} <span class="text-slate-500">of net variable premium</span></div>
                        @endif
                    </div>
                    @if ($dec['forms'])
                        <div class="lg:col-span-2">
                            <div class="label">Forms &amp; endorsements ({{ count($dec['forms']) }})</div>
                            <ul class="grid gap-x-4 text-slate-600 sm:grid-cols-2">@foreach ($dec['forms'] as $f)<li><span class="font-mono text-xs">{{ $f['code'] }}</span> {{ $f['title'] }}</li>@endforeach</ul>
                        </div>
                    @endif
                </div>
            @endif
        </details>
        <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm sm:col-span-6">
            <label class="flex items-center gap-2"><input type="hidden" name="policies[{{ $i }}][additional_insured]" value="0"><input class="check" type="checkbox" name="policies[{{ $i }}][additional_insured]" value="1" @checked($old('additional_insured', $p['additional_insured'] ?? false))> Additional insured endorsement</label>
            <label class="flex items-center gap-2"><input type="hidden" name="policies[{{ $i }}][subrogation_waived]" value="0"><input class="check" type="checkbox" name="policies[{{ $i }}][subrogation_waived]" value="1" @checked($old('subrogation_waived', $p['subrogation_waived'] ?? false))> Waiver of subrogation</label>
        </div>
    </div>
</div>
