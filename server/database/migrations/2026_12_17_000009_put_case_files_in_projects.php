<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A sag can belong to one projekt, directly — not through the projekt's
     * tags. Deleting the projekt lets go of its sager; they stay.
     */
    public function up(): void
    {
        Schema::table('case_files', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('case_files', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
