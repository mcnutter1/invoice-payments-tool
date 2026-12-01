<?php

namespace App\Services\Expenses;

use App\Models\PlatformSetting;
use App\Models\TollRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Keeps toll prices current by reading passenger-car rates published by the toll authorities.
 * Each source maps to a rate key in config/tolls.php ('source' => …). Prices that changed are added as a
 * new dated toll_rates row; unchanged prices just get their checked_at refreshed.
 */
class TollRateSync
{
    public const SOURCES = [
        'panynj' => ['short' => 'PANYNJ', 'label' => 'Port Authority of NY & NJ', 'url' => 'https://www.panynj.gov/content/bridges-tunnels/en/tolls.model.json', 'page' => 'https://www.panynj.gov/bridges-tunnels/en/tolls.html'],
        'drpa' => ['short' => 'DRPA', 'label' => 'Delaware River Port Authority', 'url' => 'https://www.drpa.org/travel/toll-schedule.html'],
        'drba' => ['short' => 'DRBA', 'label' => 'Delaware River & Bay Authority', 'url' => 'https://www.delawarememorialbridge.com/tolls'],
        'drjtbc' => ['short' => 'DRJTBC', 'label' => 'Delaware River Joint Toll Bridge Commission', 'url' => 'https://www.drjtbc.org/toll-rates/'],
    ];

    public function __construct(private readonly TollRates $rates) {}

    /** @return array{ok: bool, sources: array<string, array{ok: bool, changed: list<string>, error: ?string}>} */
    public function sync(?array $only = null): array
    {
        $previous = PlatformSetting::read('tolls.last_sync', [])['sources'] ?? [];
        $results = [];
        foreach (self::SOURCES as $source => $meta) {
            if ($only && ! in_array($source, $only, true)) continue;
            $results[$source] = $this->syncSource($source, $meta) + ['at' => now()->toIso8601String()];
            if ($results[$source]['ok']) $results[$source]['ok_at'] = $results[$source]['at'];
            else $results[$source]['ok_at'] = $previous[$source]['ok_at'] ?? null;
        }
        $this->rates->forget();
        $out = ['ok' => ! collect($results)->contains('ok', false), 'sources' => $results];
        PlatformSetting::write('tolls.last_sync', ['at' => now()->toIso8601String(), 'sources' => $results + $previous]);

        return $out;
    }

    private function syncSource(string $source, array $meta): array
    {
        try {
            $key = collect(config('tolls.rates'))->search(fn ($r) => ($r['source'] ?? null) === $source);
            if (! $key) throw new \RuntimeException('No rate in config/tolls.php uses this source.');
            $res = Http::timeout(20)->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (compatible; McNuttFinance/1.0; toll rate check)',
                'Accept' => 'text/html,application/json;q=0.9,*/*;q=0.8',
            ])->get($meta['url']);
            if (! $res->successful()) throw new \RuntimeException('HTTP '.$res->status().' from '.parse_url($meta['url'], PHP_URL_HOST));
            $found = $this->parse($source, $res->body());
            if (! $found) throw new \RuntimeException('Passenger-car rates not found — the page layout may have changed.');

            $changed = [];
            foreach ($found as $f) {
                if ($f['cash'] < 25 || $f['cash'] > 10000 || $f['pass'] < 25 || $f['pass'] > 10000) {
                    throw new \RuntimeException('Implausible rate read ($'.number_format($f['cash'] / 100, 2).' / $'.number_format($f['pass'] / 100, 2).').');
                }
                if ($c = $this->record($key, $source, $f, $meta)) $changed[] = $c;
            }

            return ['ok' => true, 'changed' => $changed, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'changed' => [], 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** Store a published price; returns a description when it's a new price. */
    private function record(string $key, string $source, array $f, array $meta): ?string
    {
        $note = 'From '.($meta['page'] ?? $meta['url']);
        $same = fn ($r) => abs($r->cash_cents - $f['cash']) < 0.005 && abs($r->pass_cents - $f['pass']) < 0.005;
        $money = '$'.number_format($f['cash'] / 100, 2).' cash / $'.number_format($f['pass'] / 100, 2).' E-ZPass';

        // Dated schedule (e.g. "July 2026 Toll Rates"): one row per effective date.
        if ($f['effective_from']) {
            $row = TollRate::where('rate_key', $key)->whereDate('effective_from', $f['effective_from'])->first();
            if ($row && $same($row)) {
                $row->update(['checked_at' => now()]);

                return null;
            }
            $inEffect = $this->rates->get($key, $f['effective_from']);
            $confirms = ! $row && abs($inEffect['cash'] - $f['cash']) < 0.005 && abs($inEffect['pass'] - $f['pass']) < 0.005;
            TollRate::updateOrCreate(['rate_key' => $key, 'effective_from' => $f['effective_from']],
                ['cash_cents' => $f['cash'], 'pass_cents' => $f['pass'], 'source' => $source, 'note' => $note, 'checked_at' => now()]);

            return $confirms ? null : $key.' '.$money.' from '.Carbon::parse($f['effective_from'])->format('M j, Y');
        }

        // Undated: compare with today's price; a change takes effect today.
        $current = $this->rates->get($key, now());
        $latest = TollRate::where('rate_key', $key)->whereDate('effective_from', '<=', now()->toDateString())->orderByDesc('effective_from')->first();
        if ($latest && $same($latest)) {
            $latest->update(['checked_at' => now()]);

            return null;
        }
        if (! $latest && abs($current['cash'] - $f['cash']) < 0.005 && abs($current['pass'] - $f['pass']) < 0.005) {
            // Confirms the built-in default: record it as verified, effective from the default's as-of month.
            TollRate::create(['rate_key' => $key, 'effective_from' => $current['verified'], 'cash_cents' => $f['cash'], 'pass_cents' => $f['pass'],
                'source' => $source, 'note' => $note, 'checked_at' => now()]);

            return null;
        }
        TollRate::updateOrCreate(['rate_key' => $key, 'effective_from' => now()->toDateString()],
            ['cash_cents' => $f['cash'], 'pass_cents' => $f['pass'], 'source' => $source, 'note' => $note, 'checked_at' => now()]);

        return $key.' '.$money.' from today';
    }

    /** @return list<array{effective_from: ?string, cash: float, pass: float}> prices in cents */
    public function parse(string $source, string $body): array
    {
        return match ($source) {
            'panynj' => $this->parsePanynj($body),
            'drpa' => $this->parseDrpa($body),
            'drba' => $this->parseDrba($body),
            'drjtbc' => $this->parseDrjtbc($body),
            default => [],
        };
    }

    /** Port Authority page model: "<Month> <Year> Toll Rates" tables; class 1 row = off-peak, peak, mid-tier, …, tolls by mail. */
    private function parsePanynj(string $json): array
    {
        $tables = [];
        $data = json_decode($json, true) ?: [];
        array_walk_recursive($data, function ($v) use (&$tables) {
            if (is_string($v) && stripos($v, '<caption') !== false && stripos($v, 'toll rates') !== false) $tables[] = $v;
        });
        $out = [];
        foreach ($tables as $t) {
            if (! preg_match('#<caption[^>]*>(.*?)</caption>#is', $t, $cap)
                || ! preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December)\s+(20\d{2})\b/i', strip_tags($cap[1]), $m)) continue;
            $from = Carbon::parse('1 '.$m[1].' '.$m[2])->toDateString();
            foreach ($this->rows($t) as $cells) {
                $text = implode(' ', $cells);
                if (! preg_match('/two axles\s*&\s*single rear wheels/i', $text) || preg_match('/trailer|discount/i', $text)) continue;
                $amounts = $this->amounts($text);
                if (count($amounts) < 3) continue;
                // Peak E-ZPass is what most weekday business trips pay; tolls by mail is the last column.
                $out[$from] = ['effective_from' => $from, 'cash' => end($amounts), 'pass' => $amounts[1]];
                break;
            }
        }

        return array_values($out);
    }

    /** DRPA toll schedule: first "7,000 lbs. & Under" row is a passenger car (same price for cash and E-ZPass). */
    private function parseDrpa(string $html): array
    {
        foreach ($this->rows($html) as $cells) {
            $text = implode(' ', $cells);
            if (preg_match('/7,000\s*lbs\.?\s*&\s*under/i', $text) && ! preg_match('/trailer/i', $text) && ($a = $this->amounts($text))) {
                return [['effective_from' => null, 'cash' => $a[0], 'pass' => $a[0]]];
            }
        }

        return [];
    }

    /** Delaware Memorial Bridge: "Passenger Cars" rows with E-ZPass and Cash columns; the lowest E-ZPass rate applies to DE & NJ tags. */
    private function parseDrba(string $html): array
    {
        $pass = $cash = [];
        foreach ($this->rows($html) as $cells) {
            $text = implode(' ', $cells);
            if (! preg_match('/^passenger cars?\b/i', trim($cells[0] ?? '')) || preg_match('/trailer/i', $text)) continue;
            $a = $this->amounts($text);
            if (isset($a[0])) $pass[] = $a[0];
            if (isset($a[1])) $cash[] = $a[1];
        }

        return $pass && $cash ? [['effective_from' => null, 'cash' => max($cash), 'pass' => min($pass)]] : [];
    }

    /** DRJTBC: "… $1.25 for E-ZPass transactions and $2.60 for TOLL BY PLATE transactions involving cars …". */
    private function parseDrjtbc(string $html): array
    {
        $text = $this->text($html);
        if (preg_match('/\$(\d+\.\d{2})\s+for\s+E-?ZPass[^$]{0,80}\$(\d+\.\d{2})\s+for\s+toll[\s-]+by[\s-]+plate/i', $text, $m)) {
            return [['effective_from' => null, 'cash' => (float) $m[2] * 100, 'pass' => (float) $m[1] * 100]];
        }

        return [];
    }

    /** @return list<list<string>> table rows as cleaned cell text */
    private function rows(string $html): array
    {
        $out = [];
        preg_match_all('#<tr[^>]*>(.*?)</tr>#is', $html, $rows);
        foreach ($rows[1] as $row) {
            preg_match_all('#<t[dh][^>]*>(.*?)</t[dh]>#is', $row, $cells);
            $out[] = array_map(fn ($c) => $this->text($c), $cells[1]);
        }

        return $out;
    }

    private function text(string $html): string
    {
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html);

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return list<float> dollar amounts in order, in cents (ignores "+$4.50"-style add-ons) */
    private function amounts(string $text): array
    {
        preg_match_all('/(?<![+\d])\$(\d{1,3}(?:,\d{3})*\.\d{2})(?!\s*each)/i', $text, $m);

        return array_map(fn ($v) => round((float) str_replace(',', '', $v) * 100, 2), $m[1]);
    }
}
