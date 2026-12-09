<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Since when, if at all, the firm has owed this person a reply.
     *
     * A third thing to know about a conversation, orthogonal to the two
     * already here. `status` is a decision somebody made (is this in the
     * queue?); `conversation_reads` is personal (have *I* looked at it?).
     * Neither answers the question the firm actually gets judged on: has
     * anybody *answered*. Reading is not replying, and three people opening
     * the same conversation is exactly how one goes quiet with nobody having
     * written back.
     *
     * A timestamp rather than a flag, because the flag is the cheap half of
     * the answer. Null means we owe nothing; a value means we owe a reply and
     * says how long it has been waiting — measured from the *first*
     * unanswered message, not the most recent one, since a customer who
     * writes three times has been waiting since the first.
     *
     * Derived, never decided: see Conversation::touchLastMessage, which keeps
     * it, and recomputeLastMessage, which works it out from scratch. Archiving
     * deliberately does not clear it — a conversation leaves the queue by
     * changing `status`, and if it comes back a month later the customer
     * really has been waiting a month.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('awaiting_since')->nullable();

            // The queue read: open conversations we owe a reply to, oldest
            // first. Ordering by the same column the filter narrows on is
            // what keeps it a single index walk.
            $table->index(['corporation_id', 'status', 'awaiting_since']);
        });

        // Per the standing note in 2026_08_23_000005: any migration altering
        // this table re-asserts the claim index, because a SQLite table
        // rebuild copies indexes without their WHERE clause and quietly turns
        // this into a plain unique one — which would let a merged-away
        // conversation hold its customer hostage forever. Adding a plain
        // nullable column should not trigger a rebuild, but the invariant is
        // not worth assuming. Both statements are valid on either engine.
        DB::statement('drop index if exists conversations_corporation_id_customer_id_unique');
        DB::statement(
            'create unique index conversations_corporation_id_customer_id_unique
             on conversations (corporation_id, customer_id)
             where customer_id is not null and deleted_at is null'
        );
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['corporation_id', 'status', 'awaiting_since']);
            $table->dropColumn('awaiting_since');
        });
    }
};
