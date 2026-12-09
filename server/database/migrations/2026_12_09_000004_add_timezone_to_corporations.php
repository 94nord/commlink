<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The zone a firm's wall-clock times mean: the visit windows it sets, and
     * the times shown to it and to its customers. Every firm is Danish today;
     * the column is there so the first one that is not needs no migration.
     *
     * A booking schedule copies it when created, so changing a firm's zone
     * later never moves the times of an invitation already sent.
     */
    public function up(): void
    {
        Schema::table('corporations', function (Blueprint $table) {
            $table->string('timezone')->default('Europe/Copenhagen');
        });
    }

    public function down(): void
    {
        Schema::table('corporations', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
