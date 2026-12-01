<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\MileageTrip;
use App\Services\Expenses\TollEstimator;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MileageRoutingTest extends TestCase
{
    private Business $b;
    private $owner;
    private string $bu;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 12:00:00');
        $this->owner = $this->makeUser();
        $this->b = $this->makeBusiness($this->owner);
        $this->bu = '/b/'.$this->b->ulid;
    }

    private function step(string $name, ?string $ref, float $miles, array $loc): array
    {
        return ['name' => $name, 'ref' => $ref, 'distance' => $miles * 1609.344, 'maneuver' => ['location' => $loc]];
    }

    /** Princeton → Midtown: NJ Turnpike then the Lincoln Tunnel eastbound into NY; plus a toll-free alternative. */
    private function osrm(): array
    {
        $steps = [
            $this->step('Washington Road', 'CR 526', 2.0, [-74.66, 40.35]),
            $this->step('New Jersey Turnpike', 'I 95; NJTP', 22.1, [-74.40, 40.45]),
            $this->step('New Jersey Turnpike Eastern Spur', 'I 95; NJTP', 6.2, [-74.10, 40.70]),
            $this->step('', null, 1.0, [-74.05, 40.76]),
            $this->step('Lincoln Tunnel', 'NJ 495', 1.6, [-74.02, 40.765]),
            $this->step('West 36th Street', null, 0.8, [-73.99, 40.757]),
        ];
        $route = ['distance' => 33.7 * 1609.344, 'duration' => 85 * 60, 'legs' => [['steps' => $steps]]];
        $free = ['distance' => 41.0 * 1609.344, 'duration' => 110 * 60, 'legs' => [['steps' => [
            $this->step('Brunswick Pike', 'US 1', 30.0, [-74.66, 40.35]),
            $this->step('Pulaski Skyway', 'US 1; US 9', 11.0, [-74.10, 40.73]),
        ]]]];

        return ['code' => 'Ok', 'routes' => [$route, $free]];
    }

    private function photon(string $name, float $lat, float $lon): array
    {
        return ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature',
            'properties' => ['name' => $name, 'housenumber' => '1', 'street' => 'Main Street', 'city' => 'Newark', 'state' => 'New Jersey', 'postcode' => '07102', 'countrycode' => 'US'],
            'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]]]]];
    }

    public function test_toll_estimator_prices_turnpike_by_distance_and_tunnel_by_direction(): void
    {
        $est = app(TollEstimator::class);
        $e = $est->estimate($this->osrm()['routes'][0]);
        $this->assertSame(['New Jersey Turnpike', 'Lincoln Tunnel'], array_column($e['items'], 'facility'));
        [$tpk, $tunnel] = $e['items'];
        $this->assertSame(28.3, $tpk['miles']);
        $this->assertSame(594, $tpk['cash']); // 28.3 mi × 21¢
        $this->assertTrue($tunnel['outbound']);
        $this->assertFalse($tunnel['return']);
        $this->assertSame(594 + 2330, $e['one_way']['cash']);
        $this->assertSame(594 * 2 + 2330, $e['round_trip']['cash']); // tunnel is only tolled into NY
        $this->assertSame(509 + 1679, $e['one_way']['pass']);

        // Same trip heading west: the tunnel is free now and charged on the return leg instead.
        $steps = [
            $this->step('West 36th Street', null, 0.8, [-73.99, 40.757]),
            $this->step('Lincoln Tunnel', 'NJ 495', 1.6, [-73.998, 40.76]),
            $this->step('Boulevard East', null, 0.4, [-74.02, 40.765]),
        ];
        $w = $est->estimate(['legs' => [['steps' => $steps]]]);
        $this->assertFalse($w['items'][0]['outbound']);
        $this->assertSame(0, $w['one_way']['cash']);
        $this->assertSame(2330, $w['round_trip']['cash']);

        $this->assertSame([], $est->estimate($this->osrm()['routes'][1])['items']);
    }

    public function test_form_embeds_address_book_and_places_endpoint_searches_osm(): void
    {
        $c = $this->makeClient($this->b, 'Mavericks Group');
        $c->update(['service_line1' => '500 Broad St', 'service_city' => 'Newark', 'service_state' => 'NJ', 'service_postal_code' => '07102']);
        $this->signIn($this->owner)->get($this->bu.'/mileage/new')->assertOk()
            ->assertSee('data-mileage-route', false)->assertSee('Mavericks Group (site)')->assertSee('500 Broad St, Newark, NJ 07102')
            ->assertSee('Auto add and link tolls');

        Http::fake(['photon.komoot.io/*' => Http::response($this->photon('Newark Penn Station', 40.7347, -74.1644))]);
        $this->signIn($this->owner)->getJson($this->bu.'/mileage/places?q=newark penn')->assertOk()
            ->assertJsonPath('results.0.label', 'Newark Penn Station')
            ->assertJsonPath('results.0.value', 'Newark Penn Station, 1 Main Street, Newark, New Jersey 07102')
            ->assertJsonPath('results.0.lat', 40.7347);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'photon.komoot.io/api') && $r['q'] === 'newark penn');
    }

    public function test_route_endpoint_geocodes_address_book_entries_and_returns_toll_scenarios(): void
    {
        Http::fake([
            'photon.komoot.io/*' => function (HttpRequest $r) {
                // "Label — address" isn't geocodable as a whole; the address part is.
                if (str_contains($r['q'], '—') || str_starts_with($r['q'], 'Nowhere')) return Http::response(['type' => 'FeatureCollection', 'features' => []]);

                return Http::response($this->photon('Site', 40.757, -73.99));
            },
            'router.project-osrm.org/*' => Http::response($this->osrm()),
        ]);

        $res = $this->signIn($this->owner)->getJson($this->bu.'/mileage/route?'.http_build_query([
            'from' => 'Home', 'from_coords' => '40.35,-74.66', 'to' => 'Mavericks Group (site) — 500 Broad St, New York, NY',
        ]))->assertOk();
        $res->assertJsonPath('routes.0.miles', 33.7)->assertJsonPath('routes.0.minutes', 85)
            ->assertJsonPath('routes.0.tolls.one_way.cash', 2924)
            ->assertJsonPath('routes.0.tolls.items.1.facility', 'Lincoln Tunnel')
            ->assertJsonPath('routes.1.label', 'Alternative 1')
            ->assertJsonPath('routes.1.tolls.one_way.cash', 0);
        $this->assertStringContainsString('New Jersey Turnpike', $res->json('routes.0.via'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'router.project-osrm.org/route/v1/driving/-74.660000,40.350000;-73.990000,40.757000'));

        $this->signIn($this->owner)->getJson($this->bu.'/mileage/route?from=Nowhere%20123&to=Elsewhere%20456')->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Nowhere 123'));
    }

    public function test_trip_with_tolls_creates_and_maintains_a_linked_toll_expense(): void
    {
        $c = $this->makeClient($this->b, 'Mavericks Group');
        $owner = $this->b->account('owner_contributions')->id;
        $card = \App\Models\ChartAccount::where('business_id', $this->b->id)->where('subtype', 'credit_card')->value('id') ?? $owner;
        $trip = [
            'trip_date' => '2026-06-10', 'purpose' => 'Site visit', 'from_location' => 'Home', 'to_location' => 'Mavericks HQ', 'miles' => '33.7', 'round_trip' => '1',
            'client_id' => $c->id, 'payment_account_id' => $owner, 'billable' => '1',
        ];
        $this->signIn($this->owner)->post($this->bu.'/mileage', $trip + [
            'tolls_action' => 'set', 'toll_payment_account_id' => $card, 'toll_route' => 'Fastest route via New Jersey Turnpike, 33.7 mi each way (round trip)',
            'tolls' => [['name' => 'New Jersey Turnpike · 28.3 mi ×2', 'amount' => '11.88'], ['name' => 'Lincoln Tunnel · tolled eastbound', 'amount' => '19.55'], ['name' => 'Ignored', 'amount' => '0']],
        ])->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'Tolls of $31.43 recorded and linked'));

        $t = MileageTrip::firstOrFail();
        $toll = Expense::findOrFail($t->toll_expense_id);
        $this->assertSame('toll', $toll->source);
        $this->assertSame(3143, $toll->total_cents);
        $this->assertSame($card, $toll->payment_account_id);
        $this->assertSame($c->id, $toll->client_id);
        $this->assertSame('Tolls: Site visit', $toll->description);
        $this->assertCount(2, $toll->lines);
        $this->assertTrue($toll->lines->every(fn ($l) => $l->billable && $l->account->system_key === 'tolls'));
        $this->assertStringContainsString('New Jersey Turnpike', $toll->notes);
        $this->assertSame($toll->id, $t->expense->fresh()->mileageTrip->tollExpense->id);
        $this->assertBalanced();

        $this->signIn($this->owner)->get($this->bu.'/expenses/'.$toll->id)->assertOk()->assertSee('Trip tolls')->assertSee('Site visit');
        $this->signIn($this->owner)->get($this->bu.'/mileage')->assertOk()->assertSee('$31.43 tolls');
        $this->signIn($this->owner)->get($this->bu.'/mileage/'.$t->id.'/edit')->assertOk()->assertSee('Linked tolls')->assertSee('Remove linked tolls');

        // Editing the trip without touching tolls keeps the toll expense in step (date, billable).
        $this->signIn($this->owner)->post($this->bu.'/mileage/'.$t->id, ['trip_date' => '2026-06-11', 'billable' => '0'] + $trip)->assertRedirect();
        $toll->refresh();
        $this->assertSame('2026-06-11', $toll->expense_date->toDateString());
        $this->assertSame(3143, $toll->total_cents);
        $this->assertFalse($toll->lines()->where('billable', true)->exists());

        // Choosing new tolls replaces the amounts on the same linked expense.
        $this->signIn($this->owner)->post($this->bu.'/mileage/'.$t->id, $trip + ['tolls_action' => 'set', 'tolls' => [['name' => 'Lincoln Tunnel', 'amount' => '16.79']]])->assertRedirect();
        $this->assertSame($toll->id, $t->fresh()->toll_expense_id);
        $this->assertSame(1679, $toll->fresh()->total_cents);
        $this->assertSame($card, $toll->fresh()->payment_account_id);

        // Remove → voided; adding again creates a fresh linked expense.
        $this->signIn($this->owner)->post($this->bu.'/mileage/'.$t->id, $trip + ['tolls_action' => 'remove'])->assertRedirect();
        $this->assertNotNull($toll->fresh()->voided_at);
        $this->signIn($this->owner)->post($this->bu.'/mileage/'.$t->id, $trip + ['tolls_action' => 'set', 'tolls' => [['name' => 'Garden State Parkway', 'amount' => '2.00']]])->assertRedirect();
        $again = Expense::findOrFail($t->fresh()->toll_expense_id);
        $this->assertNotSame($toll->id, $again->id);
        $this->assertSame($owner, $again->payment_account_id); // falls back to the trip's account

        // Deleting the trip voids both expenses.
        $this->signIn($this->owner)->post($this->bu.'/mileage/'.$t->id.'/delete')->assertRedirect();
        $this->assertNotNull($again->fresh()->voided_at);
        $this->assertNotNull($t->expense->fresh()->voided_at);
        $this->assertBalanced();
    }

    public function test_routing_can_be_disabled(): void
    {
        config(['finance.routing.enabled' => false]);
        $this->signIn($this->owner)->get($this->bu.'/mileage/new')->assertOk()->assertDontSee('data-mileage-route', false)->assertDontSee('Auto add and link tolls');
        $this->signIn($this->owner)->getJson($this->bu.'/mileage/places?q=newark')->assertOk()->assertJsonPath('results', []);
    }

    private function assertBalanced(): void
    {
        $this->assertSame((int) JournalLine::where('business_id', $this->b->id)->sum('debit_cents'), (int) JournalLine::where('business_id', $this->b->id)->sum('credit_cents'));
    }
}
