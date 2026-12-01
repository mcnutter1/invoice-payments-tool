<?php

namespace App\Console\Commands;

use App\Services\Expenses\TollRateSync;
use Illuminate\Console\Command;

class SyncTollRates extends Command
{
    protected $signature = 'finance:toll-rates';

    protected $description = 'Check toll authority websites for passenger-car toll price changes';

    public function handle(TollRateSync $sync): int
    {
        $r = $sync->sync();
        foreach ($r['sources'] as $source => $s) {
            if ($s['ok']) $this->info($source.': '.($s['changed'] ? 'updated '.implode(', ', $s['changed']) : 'no change'));
            else $this->error($source.': '.$s['error']);
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
