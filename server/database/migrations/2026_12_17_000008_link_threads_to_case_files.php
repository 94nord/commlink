<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A thread can be about a sag: every message in it, and every one that
     * comes after, is about that sag until somebody takes the link off.
     * Deleting the sag lets go of the thread, not the other way round.
     */
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->foreignId('case_file_id')->nullable()->constrained()->nullOnDelete();
        });

        // Adding a foreign key rebuilds the table on SQLite, and a rebuild
        // copies indexes without their WHERE clause (see CLAUDE.md).
        $this->assertThreadIndexes();
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('case_file_id');
        });

        $this->assertThreadIndexes();
    }

    private function assertThreadIndexes(): void
    {
        DB::statement('drop index if exists threads_identity_id_default_unique');
        DB::statement(
            'create unique index threads_identity_id_default_unique
             on threads (identity_id) where external_key is null and deleted_at is null'
        );

        DB::statement('drop index if exists threads_identity_id_external_key_unique');
        DB::statement(
            'create unique index threads_identity_id_external_key_unique
             on threads (identity_id, external_key)
             where external_key is not null and deleted_at is null'
        );
    }
};
