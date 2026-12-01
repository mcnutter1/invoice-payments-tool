<?php

/*
| Passenger-car toll defaults for the mileage "Auto add and link tolls" feature.
|
| 'rates' are prices shared by one or more facilities, in cents. unit 'crossing' = per use;
| unit 'mile' = cents per mile driven on the facility, with optional min_cash/min_pass per use.
| 'cash' is cash / toll-by-mail / toll-by-plate; 'pass' is E-ZPass. 'as_of' (YYYY-MM) is when the
| default was last verified. Rates with a 'source' are refreshed weekly from the authority's website by
| `php artisan finance:toll-rates` (App\Services\Expenses\TollRateSync); every rate can also be changed
| from Platform → Toll rates. Dated overrides live in the toll_rates table and win over these defaults.
|
| 'facilities' are matched (first match wins) against the road name and ref of every route step.
| 'direction' (east|west|north|south) marks crossings tolled in that direction of travel only.
*/

return [
    'stale_after_days' => 365,

    'rates' => [
        'panynj' => ['label' => 'Port Authority NY & NJ crossings', 'unit' => 'crossing', 'cash' => 2330, 'pass' => 1679, 'source' => 'panynj', 'as_of' => '2026-07'],
        'mta' => ['label' => 'MTA bridges & tunnels', 'unit' => 'crossing', 'cash' => 1171, 'pass' => 728, 'as_of' => '2026-01'],
        'henry_hudson' => ['label' => 'Henry Hudson Bridge', 'unit' => 'crossing', 'cash' => 862, 'pass' => 354, 'as_of' => '2026-01'],
        'cuomo_bridge' => ['label' => 'Gov. Mario M. Cuomo Bridge', 'unit' => 'crossing', 'cash' => 750, 'pass' => 575, 'as_of' => '2026-01'],
        'drpa' => ['label' => 'DRPA bridges (Philadelphia)', 'unit' => 'crossing', 'cash' => 600, 'pass' => 600, 'source' => 'drpa', 'as_of' => '2026-12'],
        'dmb' => ['label' => 'Delaware Memorial Bridge', 'unit' => 'crossing', 'cash' => 600, 'pass' => 475, 'source' => 'drba', 'as_of' => '2026-12'],
        'drjtbc' => ['label' => 'Delaware River joint toll bridges', 'unit' => 'crossing', 'cash' => 260, 'pass' => 125, 'source' => 'drjtbc', 'as_of' => '2026-12'],
        'cbbt' => ['label' => 'Chesapeake Bay Bridge-Tunnel', 'unit' => 'crossing', 'cash' => 1800, 'pass' => 1600, 'as_of' => '2026-01'],
        'bay_bridge' => ['label' => 'Chesapeake Bay Bridge (MD)', 'unit' => 'crossing', 'cash' => 600, 'pass' => 250, 'as_of' => '2026-01'],
        'baltimore_tunnels' => ['label' => 'Baltimore harbor tunnels', 'unit' => 'crossing', 'cash' => 600, 'pass' => 400, 'as_of' => '2026-01'],
        'delaware_turnpike' => ['label' => 'Delaware Turnpike', 'unit' => 'crossing', 'cash' => 500, 'pass' => 400, 'as_of' => '2026-01'],
        'nj_turnpike' => ['label' => 'New Jersey Turnpike', 'unit' => 'mile', 'cash' => 21, 'pass' => 18, 'min_cash' => 150, 'min_pass' => 130, 'as_of' => '2026-01'],
        'gsp' => ['label' => 'Garden State Parkway', 'unit' => 'mile', 'cash' => 9, 'pass' => 8, 'min_cash' => 100, 'min_pass' => 90, 'as_of' => '2026-01'],
        'ace' => ['label' => 'Atlantic City Expressway', 'unit' => 'mile', 'cash' => 10, 'pass' => 9, 'min_cash' => 100, 'min_pass' => 90, 'as_of' => '2026-01'],
        'pa_turnpike' => ['label' => 'Pennsylvania Turnpike', 'unit' => 'mile', 'cash' => 30, 'pass' => 15, 'min_cash' => 200, 'min_pass' => 100, 'as_of' => '2026-01'],
        'nys_thruway' => ['label' => 'New York State Thruway', 'unit' => 'mile', 'cash' => 8, 'pass' => 5, 'min_cash' => 100, 'min_pass' => 60, 'as_of' => '2026-01'],
        'mass_pike' => ['label' => 'Massachusetts Turnpike', 'unit' => 'mile', 'cash' => 8, 'pass' => 5, 'min_cash' => 100, 'min_pass' => 60, 'as_of' => '2026-01'],
        'ohio_turnpike' => ['label' => 'Ohio Turnpike', 'unit' => 'mile', 'cash' => 12, 'pass' => 8, 'min_cash' => 100, 'min_pass' => 75, 'as_of' => '2026-01'],
        'maine_turnpike' => ['label' => 'Maine Turnpike', 'unit' => 'mile', 'cash' => 10, 'pass' => 8, 'min_cash' => 100, 'min_pass' => 75, 'as_of' => '2026-01'],
        'florida_turnpike' => ['label' => 'Florida’s Turnpike', 'unit' => 'mile', 'cash' => 15, 'pass' => 10, 'min_cash' => 100, 'min_pass' => 75, 'as_of' => '2026-01'],
        'generic_crossing' => ['label' => 'Other toll bridges & tunnels', 'unit' => 'crossing', 'cash' => 300, 'pass' => 250, 'generic' => true, 'as_of' => '2026-01'],
        'generic_road' => ['label' => 'Other toll roads', 'unit' => 'mile', 'cash' => 10, 'pass' => 8, 'min_cash' => 100, 'min_pass' => 75, 'generic' => true, 'as_of' => '2026-01'],
    ],

    'facilities' => [
        // Port Authority of NY & NJ — tolled entering New York only.
        ['name' => 'Lincoln Tunnel', 'match' => '/lincoln tunnel/i', 'direction' => 'east', 'rate' => 'panynj'],
        ['name' => 'Holland Tunnel', 'match' => '/holland tunnel/i', 'direction' => 'east', 'rate' => 'panynj'],
        ['name' => 'George Washington Bridge', 'match' => '/george washington bridge/i', 'direction' => 'east', 'rate' => 'panynj'],
        ['name' => 'Goethals Bridge', 'match' => '/goethals bridge/i', 'direction' => 'east', 'rate' => 'panynj'],
        ['name' => 'Outerbridge Crossing', 'match' => '/outerbridge crossing/i', 'direction' => 'east', 'rate' => 'panynj'],
        ['name' => 'Bayonne Bridge', 'match' => '/bayonne bridge/i', 'direction' => 'south', 'rate' => 'panynj'],

        // MTA Bridges & Tunnels.
        ['name' => 'Verrazzano-Narrows Bridge', 'match' => '/verrazz?ano/i', 'direction' => 'west', 'rate' => 'mta'],
        ['name' => 'Hugh L. Carey Tunnel', 'match' => '/hugh l\.? carey|brooklyn.battery tunnel/i', 'rate' => 'mta'],
        ['name' => 'Queens-Midtown Tunnel', 'match' => '/queens.midtown tunnel/i', 'rate' => 'mta'],
        ['name' => 'Robert F. Kennedy Bridge', 'match' => '/robert f\.? kennedy bridge|rfk bridge|triborough bridge/i', 'rate' => 'mta'],
        ['name' => 'Throgs Neck Bridge', 'match' => '/throgs neck bridge/i', 'rate' => 'mta'],
        ['name' => 'Bronx-Whitestone Bridge', 'match' => '/whitestone bridge/i', 'rate' => 'mta'],
        ['name' => 'Henry Hudson Bridge', 'match' => '/henry hudson bridge/i', 'rate' => 'henry_hudson'],
        ['name' => 'Gov. Mario M. Cuomo Bridge', 'match' => '/mario m\.? cuomo bridge|tappan zee/i', 'direction' => 'east', 'rate' => 'cuomo_bridge'],

        // Delaware River crossings — tolled entering Pennsylvania / Delaware.
        ['name' => 'Benjamin Franklin Bridge', 'match' => '/benjamin franklin bridge|ben franklin bridge/i', 'direction' => 'west', 'rate' => 'drpa'],
        ['name' => 'Walt Whitman Bridge', 'match' => '/walt whitman bridge/i', 'direction' => 'west', 'rate' => 'drpa'],
        ['name' => 'Commodore Barry Bridge', 'match' => '/commodore barry bridge/i', 'direction' => 'west', 'rate' => 'drpa'],
        ['name' => 'Betsy Ross Bridge', 'match' => '/betsy ross bridge/i', 'direction' => 'west', 'rate' => 'drpa'],
        ['name' => 'Delaware Memorial Bridge', 'match' => '/delaware memorial bridge/i', 'direction' => 'west', 'rate' => 'dmb'],
        ['name' => 'Delaware River Joint Toll Bridge', 'match' => '/(delaware water gap|interstate 78|i-78|easton.phillipsburg|new hope.lambertville|scudder falls|trenton.morrisville|milford.montague|portland.columbia)[^;]*bridge/i', 'direction' => 'west', 'rate' => 'drjtbc'],

        // Maryland & Virginia.
        ['name' => 'Chesapeake Bay Bridge-Tunnel', 'match' => '/chesapeake bay bridge.tunnel/i', 'rate' => 'cbbt'],
        ['name' => 'Chesapeake Bay Bridge', 'match' => '/chesapeake bay bridge|william preston lane/i', 'direction' => 'east', 'rate' => 'bay_bridge'],
        ['name' => 'Fort McHenry Tunnel', 'match' => '/fort mchenry tunnel/i', 'rate' => 'baltimore_tunnels'],
        ['name' => 'Baltimore Harbor Tunnel', 'match' => '/baltimore harbor tunnel/i', 'rate' => 'baltimore_tunnels'],

        // Turnpikes, parkways and expressways (distance based).
        ['name' => 'New Jersey Turnpike', 'match' => '/new jersey turnpike|\bNJTP\b/i', 'rate' => 'nj_turnpike'],
        ['name' => 'Garden State Parkway', 'match' => '/garden state parkway|\bGSP\b/i', 'rate' => 'gsp'],
        ['name' => 'Atlantic City Expressway', 'match' => '/atlantic city expressway|\bACE\b/i', 'rate' => 'ace'],
        ['name' => 'Pennsylvania Turnpike', 'match' => '/pennsylvania turnpike|\bPA ?TPK\b/i', 'rate' => 'pa_turnpike'],
        ['name' => 'New York State Thruway', 'match' => '/new york state thruway|governor thomas e\.? dewey thruway|\bNYS ?Thruway\b/i', 'rate' => 'nys_thruway'],
        ['name' => 'Massachusetts Turnpike', 'match' => '/massachusetts turnpike|mass pike/i', 'rate' => 'mass_pike'],
        ['name' => 'Delaware Turnpike', 'match' => '/delaware turnpike/i', 'rate' => 'delaware_turnpike'],
        ['name' => 'Ohio Turnpike', 'match' => '/ohio turnpike|james w\.? shocknessy/i', 'rate' => 'ohio_turnpike'],
        ['name' => 'Maine Turnpike', 'match' => '/maine turnpike/i', 'rate' => 'maine_turnpike'],
        ['name' => 'Florida’s Turnpike', 'match' => '/florida.?s turnpike|ronald reagan turnpike/i', 'rate' => 'florida_turnpike'],

        // Anything else OpenStreetMap names as a toll road / bridge.
        ['name' => 'Toll bridge or tunnel', 'match' => '/toll (bridge|tunnel)\b/i', 'rate' => 'generic_crossing'],
        ['name' => 'Toll road', 'match' => '/\btoll ?(road|way)\b/i', 'rate' => 'generic_road'],
    ],
];
