<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Visninger (docs/cases-plan.md, decision 23): a saved set of inbox
     * filters, shared by the whole firm and listed under Indbakke.
     */
    public function up(): void
    {
        Schema::create('inbox_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // App\Inbox\ConversationFilters::normalize()'s shape.
            $table->json('filters');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['corporation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_views');
    }
};
