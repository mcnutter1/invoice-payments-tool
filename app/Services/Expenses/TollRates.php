<?php

namespace App\Services\Expenses;

use App\Models\TollRate;
use Illuminate\Support\Carbon;

/** Resolves toll prices for a date: config/tolls.php defaults overridden by the newest dated toll_rates row. */
class TollRates
{
    /** @var array<string, array> */
    private array $memo = [];

    /**
     * @return array<string, array{key: string, label: string, unit: string, cash: float, pass: float, min_cash: int, min_pass: int,
     *   source: ?string, generic: bool, effective_from: ?string, origin: string, verified: string, stale: bool}>
     */
    public function all(Carbon|string|null $date = null): array
    {
        $day = Carbon::parse($date ?? now())->toDateString();
        if (isset($this->memo[$day])) return $this->memo[$day];

        $rows = TollRate::whereDate('effective_from', '<=', $day)->orderBy('effective_from')->orderBy('id')->get()->keyBy('rate_key');
        $staleBefore = Carbon::parse($day)->subDays((int) config('tolls.stale_after_days', 365));
        $out = [];
        foreach (config('tolls.rates', []) as $key => $d) {
            $r = [
                'key' => $key, 'label' => $d['label'], 'unit' => $d['unit'] ?? 'crossing',
                'cash' => (float) $d['cash'], 'pass' => (float) $d['pass'],
                'min_cash' => (int) ($d['min_cash'] ?? 0), 'min_pass' => (int) ($d['min_pass'] ?? 0),
                'source' => $d['source'] ?? null, 'generic' => ! empty($d['generic']),
                'effective_from' => null, 'origin' => 'default',
                'verified' => Carbon::parse(($d['as_of'] ?? '2026-01').'-01')->toDateString(),
            ];
            if ($row = $rows[$key] ?? null) {
                $r = array_merge($r, [
                    'cash' => $row->cash_cents, 'pass' => $row->pass_cents,
                    'min_cash' => (int) ($row->min_cash_cents ?? $r['min_cash']), 'min_pass' => (int) ($row->min_pass_cents ?? $r['min_pass']),
                    'effective_from' => $row->effective_from->toDateString(), 'origin' => $row->source,
                    'verified' => max($r['verified'], ($row->checked_at ?? $row->created_at ?? $row->effective_from)->toDateString()),
                ]);
            }
            $r['stale'] = Carbon::parse($r['verified'])->lt($staleBefore);
            $out[$key] = $r;
        }

        return $this->memo[$day] = $out;
    }

    public function get(string $key, Carbon|string|null $date = null): ?array
    {
        return $this->all($date)[$key] ?? null;
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
