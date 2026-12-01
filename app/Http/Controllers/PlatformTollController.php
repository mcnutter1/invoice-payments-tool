<?php

namespace App\Http\Controllers;

use App\Models\PlatformSetting;
use App\Models\TollRate;
use App\Services\Audit;
use App\Services\Expenses\TollRates;
use App\Services\Expenses\TollRateSync;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Application-level toll prices used to estimate mileage-trip tolls (shared by all businesses). */
class PlatformTollController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless($this->ctx()->user?->isPlatformAdmin(), 403);
    }

    public function index(TollRates $rates)
    {
        $this->authorizeAdmin();

        return view('platform.toll-rates', [
            'rates' => $rates->all(),
            'history' => TollRate::orderByDesc('effective_from')->orderByDesc('id')->get()->groupBy('rate_key'),
            'lastSync' => PlatformSetting::read('tolls.last_sync'),
            'sources' => TollRateSync::SOURCES,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'rate_key' => ['required', Rule::in(array_keys(config('tolls.rates')))],
            'effective_from' => ['required', 'date'],
            'cash' => ['required', 'numeric', 'min:0', 'max:500'],
            'pass' => ['required', 'numeric', 'min:0', 'max:500'],
            'min_cash' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'min_pass' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        // Crossings are entered in dollars; distance-priced roads in cents per mile.
        $perMile = (config('tolls.rates')[$data['rate_key']]['unit'] ?? 'crossing') === 'mile';
        $toCents = fn ($v) => $v === null || $v === '' ? null : round((float) $v * ($perMile ? 1 : 100), 2);
        $rate = TollRate::updateOrCreate(['rate_key' => $data['rate_key'], 'effective_from' => $data['effective_from']], [
            'cash_cents' => $toCents($data['cash']), 'pass_cents' => $toCents($data['pass']),
            'min_cash_cents' => $perMile && isset($data['min_cash']) ? (int) round($data['min_cash'] * 100) : null,
            'min_pass_cents' => $perMile && isset($data['min_pass']) ? (int) round($data['min_pass'] * 100) : null,
            'source' => 'manual', 'note' => $data['note'] ?? null, 'checked_at' => now(),
        ]);
        Audit::log(null, 'toll_rate.saved', $rate, null, $rate->only(['rate_key', 'effective_from', 'cash_cents', 'pass_cents']));

        return back()->with('status', 'Toll rate saved.');
    }

    public function destroy(int $id)
    {
        $this->authorizeAdmin();
        $rate = TollRate::findOrFail($id);
        Audit::log(null, 'toll_rate.deleted', $rate, $rate->only(['rate_key', 'effective_from', 'cash_cents', 'pass_cents', 'source']));
        $rate->delete();

        return back()->with('status', 'Rate removed. Recorded toll expenses are unchanged.');
    }

    public function sync(TollRateSync $sync)
    {
        $this->authorizeAdmin();
        $r = $sync->sync();
        $changed = collect($r['sources'])->pluck('changed')->flatten()->all();
        $failed = collect($r['sources'])->reject(fn ($s) => $s['ok'])->keys()->all();

        return back()->with('status', ($changed ? 'Updated: '.implode('; ', $changed).'.' : 'Published toll prices match.')
            .($failed ? ' Could not check: '.implode(', ', $failed).'.' : ''));
    }
}
