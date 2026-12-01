<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mileage_trips', function (Blueprint $table) {
            // Toll expense created with "Auto add and link tolls" (expenses.source = 'toll').
            $table->unsignedBigInteger('toll_expense_id')->nullable();
            $table->index(['business_id', 'toll_expense_id']);
        });
    }

    public function down(): void
    {
        Schema::table('mileage_trips', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'toll_expense_id']);
            $table->dropColumn('toll_expense_id');
        });
    }
};
