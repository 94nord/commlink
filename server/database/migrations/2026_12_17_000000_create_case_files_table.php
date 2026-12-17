<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A sag (docs/cases-plan.md): one piece of work for one customer. Called
     * `case_files` because `Case` is a reserved word in PHP.
     *
     * Never required — customers, conversations and messages work without
     * one. The reference is the firm's own case number, free text: it may
     * later mirror one from a host system, which is what `external_ref` is
     * for (X2).
     */
    public function up(): void
    {
        Schema::create('case_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('reference')->nullable();
            $table->string('address')->nullable();
            $table->string('status')->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->externalRef();
            $table->timestamps();

            $table->index(['corporation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::drop('case_files');
    }
};
