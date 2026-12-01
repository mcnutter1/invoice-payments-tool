<?php

namespace Tests\Feature;

use App\Models\PlatformSetting;
use App\Models\TollRate;
use App\Services\Expenses\TollEstimator;
use App\Services\Expenses\TollRates;
use App\Services\Expenses\TollRateSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TollRateSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 12:00:00');
    }

    /** Trimmed copies of the published pages (structure as of Dec 2026). */
    private function panynj(string $caption = 'July 2026 Toll Rates', array $class1 = ['$14.79', '$16.79', '$19.55', '$23.30']): string
    {
        [$off, $peak, $mid, $mail] = $class1;
        $table = '<table><caption style="text-align: center;">'.$caption.'</caption><tbody>'
            .'<tr><td colspan="2"><b>CLASS</b></td><td><b>VEHICLE TYPE</b></td><td><b>EASTBOUND<br>TOLL ONLY</b></td><td><b>TOLLS BY MAIL<br>ALL HOURS</b></td></tr>'
            .'<tr><td><b>1</b></td><td><p><b>VEHICLES WITH TWO AXLES &amp; SINGLE REAR WHEELS</b></p><p>(Includes Two Axle Recreational Vehicles with Single Rear Wheels &amp; No Additional Axles in Tow)</p></td>'
            ."<td><b>2</b></td><td><b>{$off}</b><br></td><td><b>{$peak}</b></td><td><b>{$mid}</b></td><td><b>N/A</b></td><td><b>{$mail}</b></td></tr>"
            .'<tr><td><b>7</b></td><td><b>CLASS 1 OR 11 WITH TRAILER</b></td><td>3 &amp; Up</td><td><b>$28.59</b> Additional Axles <b>$13.80 each</b></td><td><b>$44.60</b></td></tr>'
            .'</tbody></table>';

        return json_encode([':children' => ['/bridges-tunnels/en/tolls' => [':items' => ['root' => [':items' => ['text_1' => ['text' => $table]]]]]]]);
    }

    private const DRPA = '<table><tr><th>Vehicle Classification</th><th>Toll</th></tr>'
        .'<tr><td>7,000 lbs. &amp; Under gross vehicle weight rating (GVWR)</td><td>$6.00</td></tr>'
        .'<tr><td>7,000 lbs. &amp; Under GVWR with one axle trailer</td><td>$10.50</td></tr><tr><td>Each additional trailer axle</td><td>+$4.50</td></tr></table>';

    private const DRBA = '<table><tr><th>Vehicle Class</th><th>No. of Axles</th><th>E-ZPass</th><th>Cash</th></tr>'
        .'<tr><td>Passenger Cars (DE &amp; NJ E-ZPass) Includes All Four-Tire Types</td><td>2</td><td>$4.75</td><td>N/A</td></tr>'
        .'<tr><td>Passenger Cars Includes All Four-Tire Types: Vans, SUV</td><td>2</td><td>$5.00</td><td>$6.00</td></tr>'
        .'<tr><td>Passenger Car with One Axle Trailer</td><td>3</td><td>$7.50</td><td>$9.00</td></tr></table>';

    private const DRJTBC = '<p>Since the bridge primarily serves job commuters, the two prevailing toll rates are $1.25 for E-ZPass transactions and $2.60 for TOLL BY PLATE transactions involving cars, pickup trucks, SUVs.</p>';

    /** Page bodies served by the fake HTTP client: host => body or [status, body]. */
    private array $pages = [];

    private function fake(): void
    {
        $this->pages = [
            'www.panynj.gov' => $this->panynj(), 'www.drpa.org' => self::DRPA,
            'www.delawarememorialbridge.com' => self::DRBA, 'www.drjtbc.org' => self::DRJTBC,
        ];
        Http::fake(function ($request) {
            $page = $this->pages[parse_url($request->url(), PHP_URL_HOST)] ?? [404, ''];

            return is_array($page) ? Http::response($page[1], $page[0]) : Http::response($page);
        });
    }

    public function test_parsers_read_passenger_car_rates(): void
    {
        $sync = app(TollRateSync::class);
        $this->assertSame([['effective_from' => '2026-07-01', 'cash' => 2330.0, 'pass' => 1679.0]], $sync->parse('panynj', $this->panynj()));
        $this->assertSame([['effective_from' => null, 'cash' => 600.0, 'pass' => 600.0]], $sync->parse('drpa', self::DRPA));
        $this->assertSame([['effective_from' => null, 'cash' => 600.0, 'pass' => 475.0]], $sync->parse('drba', self::DRBA));
        $this->assertSame([['effective_from' => null, 'cash' => 260.0, 'pass' => 125.0]], $sync->parse('drjtbc', self::DRJTBC));
        $this->assertSame([], $sync->parse('drpa', '<p>Site redesigned</p>'));
    }

    public function test_sync_confirms_defaults_records_changes_and_reports_failures(): void
    {
        $this->fake();
        $r = app(TollRateSync::class)->sync();
        $this->assertTrue($r['ok']);
        $this->assertSame([], collect($r['sources'])->pluck('changed')->flatten()->all()); // matches the built-in defaults
        $this->assertSame(4, TollRate::count());
        $this->assertTrue(TollRate::whereNotNull('checked_at')->count() === 4);
        $this->assertFalse(app(TollRates::class)->get('panynj')['stale']);

        // A price change and a newly published future schedule.
        Carbon::setTestNow('2026-12-10 12:00:00');
        $twoTables = json_encode(['a' => json_decode($this->panynj(), true), 'b' => json_decode($this->panynj('January 2027 Toll Rates', ['$15.29', '$17.29', '$20.15', '$24.00']), true)]);
        $this->pages = [
            'www.panynj.gov' => $twoTables, 'www.drpa.org' => str_replace('$6.00', '$6.50', self::DRPA),
            'www.delawarememorialbridge.com' => '<p>Maintenance</p>', 'www.drjtbc.org' => [503, ''],
        ];
        $r = app(TollRateSync::class)->sync();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('2027', implode(' ', $r['sources']['panynj']['changed']));
        $this->assertSame(['drpa $6.50 cash / $6.50 E-ZPass from today'], $r['sources']['drpa']['changed']);
        $this->assertStringContainsString('not found', $r['sources']['drba']['error']);
        $this->assertStringContainsString('HTTP 503', $r['sources']['drjtbc']['error']);
        $this->assertSame('2026-12-03T12:00:00+00:00', PlatformSetting::read('tolls.last_sync')['sources']['drjtbc']['ok_at']);

        $rates = new TollRates;
        $this->assertSame(600.0, $rates->get('drpa', '2026-12-09')['cash']);
        $this->assertSame(650.0, $rates->get('drpa', '2026-12-10')['cash']);
        $this->assertSame(2330.0, $rates->get('panynj', '2026-12-31')['cash']);
        $this->assertSame(2400.0, $rates->get('panynj', '2027-01-01')['cash']);
        $this->assertSame(1729.0, $rates->get('panynj', '2027-01-01')['pass']);
    }

    public function test_estimates_use_the_rate_in_effect_on_the_trip_date_and_flag_stale_rates(): void
    {
        TollRate::create(['rate_key' => 'panynj', 'effective_from' => '2027-01-01', 'cash_cents' => 2400, 'pass_cents' => 1729, 'source' => 'panynj', 'checked_at' => now()]);
        $route = ['legs' => [['steps' => [
            ['name' => 'Lincoln Tunnel', 'ref' => 'NJ 495', 'distance' => 2500, 'maneuver' => ['location' => [-74.02, 40.765]]],
            ['name' => 'West 39th Street', 'ref' => null, 'distance' => 300, 'maneuver' => ['location' => [-73.99, 40.757]]],
        ]]]];
        $est = app(TollEstimator::class);
        $this->assertSame(2330, $est->estimate($route, '2026-12-15')['one_way']['cash']);
        $this->assertSame(2400, $est->estimate($route, '2027-01-02')['one_way']['cash']);
        $this->assertFalse($est->estimate($route, '2026-12-15')['items'][0]['stale']);

        // A manually maintained rate that hasn't been confirmed in over a year is flagged.
        Carbon::setTestNow('2027-03-01');
        $this->assertTrue((new TollRates)->get('nj_turnpike')['stale']);
        $this->assertFalse((new TollRates)->get('panynj', '2027-03-01')['stale']);
    }

    public function test_platform_toll_rates_page(): void
    {
        $admin = $this->makeUser('u_root', null, ['admin', 'user']);
        $this->fake();
        $this->signIn($admin)->get('/platform/toll-rates')->assertOk()->assertSee('Port Authority NY &amp; NJ crossings', false)->assertSee('$23.30')->assertSee('Not checked');
        $this->signIn($admin)->post('/platform/toll-rates/sync')->assertRedirect()->assertSessionHas('status', 'Published toll prices match.');
        $this->signIn($admin)->get('/platform/toll-rates')->assertOk()->assertSee('Rate history')->assertDontSee('Not checked');

        // Per-mile roads are entered in cents per mile; minimums in dollars.
        $this->signIn($admin)->post('/platform/toll-rates', ['rate_key' => 'nj_turnpike', 'effective_from' => '2027-01-01', 'cash' => '22.5', 'pass' => '19', 'min_cash' => '1.75'])->assertRedirect();
        $r = (new TollRates)->get('nj_turnpike', '2027-01-05');
        $this->assertSame([22.5, 19.0, 175, 130], [$r['cash'], $r['pass'], $r['min_cash'], $r['min_pass']]);
        $this->signIn($admin)->post('/platform/toll-rates', ['rate_key' => 'mta', 'effective_from' => '2026-12-01', 'cash' => '11.90', 'pass' => '7.40'])->assertRedirect();
        $this->assertSame(1190.0, (new TollRates)->get('mta')['cash']);
        $this->signIn($admin)->post('/platform/toll-rates', ['rate_key' => 'nope', 'effective_from' => '2026-12-01', 'cash' => '1', 'pass' => '1'])->assertSessionHasErrors('rate_key');

        $id = TollRate::where('rate_key', 'mta')->value('id');
        $this->signIn($admin)->post('/platform/toll-rates/'.$id.'/delete')->assertRedirect();
        $this->assertSame(1171.0, (new TollRates)->get('mta')['cash']);

        $owner = $this->makeUser();
        $this->signIn($owner)->get('/platform/toll-rates')->assertForbidden();
        $this->signIn($owner)->post('/platform/toll-rates/sync')->assertForbidden();
        $this->artisan('finance:toll-rates')->assertSuccessful();
    }
}
