<?php

namespace App\Services\Expenses;

use App\Exceptions\DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Address search and driving routes from OpenStreetMap services (Photon geocoder, OSRM router). */
class RouteFinder
{
    private const METERS_PER_MILE = 1609.344;

    public function __construct(private readonly TollEstimator $tolls) {}

    public function enabled(): bool
    {
        return (bool) config('finance.routing.enabled');
    }

    /**
     * Address / place suggestions for a partial query.
     *
     * @param  array{lat: float, lon: float}|null  $near  bias results toward this point
     * @return list<array{label: string, detail: string, value: string, lat: float, lon: float}>
     */
    public function suggest(string $q, ?array $near = null, int $limit = 6): array
    {
        $q = trim(preg_replace('/\s+/', ' ', $q));
        if (! $this->enabled() || mb_strlen($q) < 3) return [];
        $params = ['q' => mb_substr($q, 0, 200), 'limit' => $limit, 'lang' => 'en'];
        if ($near) $params += ['lat' => round($near['lat'], 3), 'lon' => round($near['lon'], 3)];
        $key = 'route:suggest:'.md5(json_encode($params));
        if (is_array($hit = Cache::get($key))) return $hit;

        $res = $this->get(config('finance.routing.geocoder_url').'/api', $params);
        if (! $res?->successful()) throw new DomainException('Address search is unavailable right now.');
        $out = [];
        foreach ($res->json('features') ?? [] as $f) {
            if ($p = $this->place($f)) $out[$p['value']] ??= $p;
        }
        $out = array_values($out);
        Cache::put($key, $out, now()->addDays((int) config('finance.routing.cache_days', 30)));

        return $out;
    }

    /**
     * Best match for a free-text address. "Label — address" values from the address book are
     * retried with just the address part.
     *
     * @return array{label: string, lat: float, lon: float}|null
     */
    public function geocode(string $text, ?array $near = null): ?array
    {
        $text = trim($text);
        if ($text === '') return null;
        $tries = array_unique(array_filter([$text, str_contains($text, ' — ') ? trim(substr($text, strpos($text, ' — ') + strlen(' — '))) : null]));
        foreach ($tries as $t) {
            if ($p = $this->suggest($t, $near, 1)[0] ?? null) return ['label' => $p['value'], 'lat' => $p['lat'], 'lon' => $p['lon']];
        }

        return null;
    }

    /**
     * Driving routes (fastest first, then alternatives) with distance, time and estimated tolls.
     *
     * @param  array{lat: float, lon: float}  $from
     * @param  array{lat: float, lon: float}  $to
     * @param  string|null  $date  trip date for toll prices
     */
    public function routes(array $from, array $to, ?string $date = null): array
    {
        if (! $this->enabled()) throw new DomainException('Route lookup is turned off.');
        $coords = sprintf('%.6F,%.6F;%.6F,%.6F', $from['lon'], $from['lat'], $to['lon'], $to['lat']);
        $key = 'route:osrm:'.md5($coords);
        $data = Cache::get($key);
        if (! is_array($data)) {
            $res = $this->get(config('finance.routing.router_url').'/route/v1/driving/'.$coords, [
                'overview' => 'false', 'steps' => 'true', 'alternatives' => 3,
            ]);
            $data = $res?->json() ?? [];
            if (! $res?->successful() || ($data['code'] ?? '') !== 'Ok' || empty($data['routes'])) {
                throw new DomainException(($data['code'] ?? '') === 'NoRoute' ? 'No driving route was found between these places.' : 'Route lookup is unavailable right now — enter the miles manually.');
            }
            Cache::put($key, $data, now()->addDays((int) config('finance.routing.cache_days', 30)));
        }

        $out = [];
        foreach ($data['routes'] as $i => $r) {
            $out[] = [
                'id' => $i,
                'label' => $i === 0 ? 'Fastest route' : 'Alternative '.$i,
                'via' => $this->via($r),
                'miles' => round(($r['distance'] ?? 0) / self::METERS_PER_MILE, 1),
                'minutes' => (int) round(($r['duration'] ?? 0) / 60),
                'tolls' => $this->tolls->estimate($r, $date),
            ];
        }

        return $out;
    }

    /** GET JSON; null when the service can't be reached. */
    private function get(string $url, array $params): ?\Illuminate\Http\Client\Response
    {
        try {
            return Http::timeout((int) config('finance.routing.timeout', 6))->acceptJson()
                ->withUserAgent((string) config('finance.routing.user_agent'))
                ->get($url, $params);
        } catch (Throwable) {
            return null;
        }
    }

    private function place(array $f): ?array
    {
        $p = $f['properties'] ?? [];
        [$lon, $lat] = $f['geometry']['coordinates'] ?? [null, null];
        if (! is_numeric($lat) || ! is_numeric($lon)) return null;
        $street = trim(($p['housenumber'] ?? '').' '.($p['street'] ?? ''));
        $region = trim(implode(' ', array_filter([$p['state'] ?? null, $p['postcode'] ?? null])));
        $locality = implode(', ', array_filter([$p['city'] ?? ($p['locality'] ?? $p['district'] ?? null), $region ?: null]));
        $address = implode(', ', array_filter([$street ?: null, $locality ?: null, ($p['countrycode'] ?? 'US') !== 'US' ? ($p['country'] ?? null) : null]));
        $name = $p['name'] ?? null;
        if ($name && ($name === $street || $name === ($p['city'] ?? null))) $name = null;
        $label = $name ?: ($street ?: ($address ?: null));
        if (! $label) return null;
        $value = mb_substr($name ? $name.($address ? ', '.$address : '') : $address, 0, 200);

        return ['label' => $label, 'detail' => $name ? $address : $locality, 'value' => $value, 'lat' => (float) $lat, 'lon' => (float) $lon];
    }

    /** The one or two roads that carry most of the route, e.g. "NJTP / US 1". */
    private function via(array $route): string
    {
        $by = [];
        foreach ($route['legs'] ?? [] as $leg) {
            foreach ($leg['steps'] ?? [] as $s) {
                $ref = trim(explode(';', (string) ($s['ref'] ?? ''))[0]);
                $road = ($s['name'] ?? '') !== '' ? $s['name'] : $ref;
                if ($road !== '') $by[$road] = ($by[$road] ?? 0) + ($s['distance'] ?? 0);
            }
        }
        arsort($by);
        $total = max(1, $route['distance'] ?? 1);

        return implode(', ', array_slice(array_keys(array_filter($by, fn ($m) => $m / $total >= 0.08)), 0, 2));
    }

    /** Parse "lat,lon". */
    public static function point(?string $s): ?array
    {
        if (! $s || ! preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $s, $m)) return null;
        [$lat, $lon] = [(float) $m[1], (float) $m[2]];

        return abs($lat) <= 90 && abs($lon) <= 180 ? ['lat' => $lat, 'lon' => $lon] : null;
    }

    /** Swallow network failures for best-effort callers. */
    public function quietly(callable $fn, mixed $default = null): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return $default;
        }
    }
}
