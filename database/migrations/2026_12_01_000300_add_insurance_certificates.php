<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            // Agency, insured, policies and wording for the business's own certificate of insurance.
            $table->json('insurance_settings')->nullable();
        });

        // Every certificate issued is kept (with its exact PDF) as evidence of what was certified, to whom and when.
        Schema::create('insurance_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('number', 30);
            $table->string('verify_code', 32)->unique();
            $table->string('holder_name', 200);
            $table->text('holder_address')->nullable();
            $table->json('data'); // snapshot: insured, producer, policies, wording, signer
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('trigger', 20)->default('staff'); // staff | client
            $table->foreignId('issued_by')->nullable()->constrained('users');
            $table->timestamp('issued_at');
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'client_id']);
            $table->foreign(['business_id', 'client_id'])->references(['business_id', 'id'])->on('clients');
        });

        Schema::table('public_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('insurance_certificate_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('public_tokens', fn (Blueprint $table) => $table->dropColumn('insurance_certificate_id'));
        Schema::dropIfExists('insurance_certificates');
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('insurance_settings'));
    }
};
