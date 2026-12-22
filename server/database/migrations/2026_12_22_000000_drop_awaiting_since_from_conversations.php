<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The inbox no longer says who is waiting for a reply: a conversation is
     * open or archived, and nothing else. The value was derived from the
     * timeline, so nothing anybody wrote is lost with it.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['corporation_id', 'status', 'awaiting_since']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('awaiting_since');
        });

        $this->assertClaimIndex();
    }

    /**
     * Brings the column back empty.
     */
    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('awaiting_since')->nullable();
            $table->index(['corporation_id', 'status', 'awaiting_since']);
        });

        $this->assertClaimIndex();
    }

    /**
     * Dropping a column can make SQLite rebuild the table, and a rebuild
     * copies indexes without their WHERE clause (see
     * 2026_08_23_000008_identities_belong_to_customers).
     */
    private function assertClaimIndex(): void
    {
        DB::statement('drop index if exists conversations_corporation_id_customer_id_unique');
        DB::statement(
            'create unique index conversations_corporation_id_customer_id_unique
             on conversations (corporation_id, customer_id)
             where customer_id is not null and deleted_at is null'
        );
    }
};
