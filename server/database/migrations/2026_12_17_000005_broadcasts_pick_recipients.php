<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recipients are now picked from a list, not read off one tag, so a
     * broadcast need not have a tag at all. Older ones keep theirs.
     */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->string('tag_name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->string('tag_name')->nullable(false)->default('')->change();
        });
    }
};
