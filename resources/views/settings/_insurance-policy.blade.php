@php
    $p ??= ['type' => 'professional', 'label' => '', 'insurer' => '', 'naic' => '', 'policy_number' => '', 'basis' => 'claims_made', 'effective' => '', 'expiration' => '', 'limits' => [], 'notes' => ''];
    $old = fn (string $f, $default = '') => old("policies.$i.$f", $default);
    $today = $biz->localToday()->toDateString();
    $state = ! $p['policy_number'] ? null : (($p['expiration'] ?? '') <= $today ? ['Expired', 'chip-red'] : (($p['effective'] ?? '') > $today ? ['Starts '.\Illuminate\Support\Carbon::parse($p['effective'])->format('M j, Y'), 'chip-blue'] : ['In force', 'chip-green']));
    $types = \App\Services\Insurance\InsuranceService::COVERAGE_TYPES;
    $label = $p['label'] === ($types[$p['type']] ?? null) ? '' : $p['label'];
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
    </div>
</div>
