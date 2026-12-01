<?php

namespace App\Services\Expenses;

use App\Models\Business;
use App\Models\Client;
use App\Models\MileageTrip;
use App\Models\Vendor;

/** Saved places for mileage From/To pickers: the business office, client sites, vendors and frequent trip ends. */
class PlaceBook
{
    /** @return list<array{group: string, label: string, detail: string, value: string}> */
    public function entries(Business $b): array
    {
        $out = [];
        $add = function (string $group, string $label, string $address) use (&$out) {
            $address = trim(preg_replace('/\s*\n\s*/', ', ', $address), " ,");
            if ($address === '') return;
            $value = mb_substr($label.' — '.$address, 0, 200);
            $out[mb_strtolower($value)] ??= ['group' => $group, 'label' => $label, 'detail' => $address, 'value' => $value];
        };

        if ($lines = $b->addressLines()) $add('Address book', $b->name().' (office)', implode(', ', $lines));

        $clients = Client::where('business_id', $b->id)->where('status', 'active')->orderBy('display_name')->limit(500)->get();
        foreach ($clients as $c) {
            $site = $this->clientAddress($c, 'service');
            $billing = $this->clientAddress($c, 'billing');
            if ($site) $add('Clients', $c->display_name.' (site)', $site);
            if ($billing && $billing !== $site) $add('Clients', $c->display_name.($site ? ' (billing)' : ''), $billing);
        }

        foreach (Vendor::where('business_id', $b->id)->where('status', 'active')->whereNotNull('address')->orderBy('name')->limit(300)->get(['name', 'address']) as $v) {
            $add('Vendors', $v->name, (string) $v->address);
        }

        $known = array_keys($out);
        $recent = MileageTrip::where('business_id', $b->id)->latest('trip_date')->limit(500)->get(['from_location', 'to_location'])
            ->flatMap(fn ($t) => [$t->from_location, $t->to_location])->filter()->countBy()->sortDesc()->keys()->take(25);
        foreach ($recent as $loc) {
            if (in_array(mb_strtolower($loc), $known, true)) continue;
            [$label, $detail] = str_contains($loc, ' — ') ? explode(' — ', $loc, 2) : [$loc, ''];
            $out[mb_strtolower($loc)] ??= ['group' => 'Frequent destinations', 'label' => $label, 'detail' => $detail, 'value' => $loc];
        }

        return array_values($out);
    }

    private function clientAddress(Client $c, string $p): ?string
    {
        $region = trim(implode(' ', array_filter([$c->{"{$p}_state"}, $c->{"{$p}_postal_code"}])));
        $parts = array_filter([$c->{"{$p}_line1"}, $c->{"{$p}_city"}, $region ?: null]);

        return $c->{"{$p}_line1"} || $c->{"{$p}_city"} ? implode(', ', $parts) : null;
    }
}
