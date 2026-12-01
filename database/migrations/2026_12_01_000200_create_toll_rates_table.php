<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Platform-wide dated overrides of the toll defaults in config/tolls.php (key = config rates key).
        Schema::create('toll_rates', function (Blueprint $table) {
            $table->id();
            $table->string('rate_key', 40);
            $table->date('effective_from');
            // Cents per crossing, or cents per mile for distance-priced roads.
            $table->decimal('cash_cents', 10, 2);
            $table->decimal('pass_cents', 10, 2);
            $table->unsignedInteger('min_cash_cents')->nullable();
            $table->unsignedInteger('min_pass_cents')->nullable();
            $table->string('source', 40)->default('manual'); // manual | panynj | drpa | drba | drjtbc
            $table->string('note')->nullable();
            // Last time the authority's published price was confirmed to match.
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['rate_key', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('toll_rates');
    }
};
