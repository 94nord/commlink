<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A tag's colour now follows from its name (App\Enums\TagColor::forName)
     * rather than being stored, so the column goes. The tags table carries
     * no partial index for SQLite to lose in the rebuild.
     */
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->string('color', 16)->default('blue')->after('name');
        });
    }
};
