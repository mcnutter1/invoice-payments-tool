<?php

namespace App\Services\Expenses;

/**
 * Estimates passenger-car tolls on an OSRM driving route by matching each step's road name/ref
 * against the facility table in config/tolls.php.
 */
class TollEstimator
{
    private const METERS_PER_MILE = 1609.344;

    public function __construct(private readonly TollRates $rates) {}

    /**
     * @param  array  $route  OSRM route (with legs[].steps[])
     * @param  string|null  $date  trip date; prices in effect on that day are used
     * @return array{items: list<array>, one_way: array{cash:int, pass:int}, round_trip: array{cash:int, pass:int}}
     */
    public function estimate(array $route, ?string $date = null): array
    {
        $facilities = array_values(array_filter(config('tolls.facilities', []), fn ($f) => isset($f['rate'])));
        $rates = $this->rates->all($date);
        $steps = [];
        foreach ($route['legs'] ?? [] as $leg) foreach ($leg['steps'] ?? [] as $s) $steps[] = $s;

        $hits = [];
        foreach ($steps as $i => $s) {
            $text = trim(($s['name'] ?? '').'; '.($s['ref'] ?? ''), '; ');
            if ($text === '' || ($s['distance'] ?? 0) <= 0) continue;
            foreach ($facilities as $k => $f) {
                if (@preg_match($f['match'], $text)) {
                    $hits[$k]['meters'] = ($hits[$k]['meters'] ?? 0) + (float) $s['distance'];
                    $hits[$k]['start'] ??= $s['maneuver']['location'] ?? null;
                    $hits[$k]['end'] = $steps[$i + 1]['maneuver']['location'] ?? ($s['maneuver']['location'] ?? null);
                    $hits[$k]['order'] ??= $i;
                    break;
                }
            }
        }
        uasort($hits, fn ($a, $b) => $a['order'] <=> $b['order']);

        $items = [];
        foreach ($hits as $k => $h) {
            if ($rate = $rates[$facilities[$k]['rate']] ?? null) $items[] = $this->price($facilities[$k], $rate, $h);
        }

        $sum = fn (string $mode, bool $round) => array_sum(array_map(fn ($it) => ($it['outbound'] ? $it[$mode] : 0) + ($round && $it['return'] ? $it[$mode] : 0), $items));

        return [
            'items' => $items,
            'one_way' => ['cash' => $sum('cash', false), 'pass' => $sum('pass', false)],
            'round_trip' => ['cash' => $sum('cash', true), 'pass' => $sum('pass', true)],
        ];
    }

    private function price(array $f, array $rate, array $hit): array
    {
        $miles = round($hit['meters'] / self::METERS_PER_MILE, 1);
        $item = ['facility' => $f['name'], 'detail' => null, 'miles' => null, 'cash' => 0, 'pass' => 0, 'outbound' => true, 'return' => true,
            'generic' => $rate['generic'], 'rate' => $rate['key'], 'verified' => $rate['verified'], 'stale' => $rate['stale']];

        if ($rate['unit'] === 'mile') {
            $item['miles'] = $miles;
            $item['detail'] = $miles.' mi';
            foreach (['cash', 'pass'] as $m) {
                $item[$m] = max((int) round($miles * $rate[$m]), $rate['min_'.$m]);
            }
        } else {
            $item['cash'] = (int) round($rate['cash']);
            $item['pass'] = (int) round($rate['pass']);
        }

        if ($dir = $f['direction'] ?? null) {
            $charged = $this->travels($dir, $hit['start'], $hit['end']);
            $item['outbound'] = $charged;
            $item['return'] = ! $charged;
            $item['detail'] = 'tolled '.$dir.'bound'.($charged ? '' : ' — charged on the return trip');
        }

        return $item;
    }

    /** Whether travel from $a to $b ([lon, lat]) heads in the given compass direction. Unknown → true. */
    private function travels(string $dir, ?array $a, ?array $b): bool
    {
        if (! $a || ! $b) return true;
        $dLon = (float) $b[0] - (float) $a[0];
        $dLat = (float) $b[1] - (float) $a[1];
        if (abs($dLon) < 1e-6 && abs($dLat) < 1e-6) return true;

        return match ($dir) {
            'east' => $dLon > 0, 'west' => $dLon < 0, 'north' => $dLat > 0, 'south' => $dLat < 0, default => true,
        };
    }
}
