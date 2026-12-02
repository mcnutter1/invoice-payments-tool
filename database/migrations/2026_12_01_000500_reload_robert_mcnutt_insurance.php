<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Re-runs the Robert McNutt insurance load: the first version only matched the exact name "Robert McNutt LLC",
 * so it skipped the business named "ROBERT MCNUTT CONSULTING". The load is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2026_12_01_000400_seed_robert_mcnutt_llc_insurance.php')->load();
    }

    public function down(): void
    {
        //
    }
};
