<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Some things a customer hands the firm arrived by no channel at all.
     *
     * Photos uploaded through a texted link are the first: the link is the
     * door they came through, not a transport, and there is no address on the
     * other end of it. Filing them on the SMS thread — which is what happened
     * until now — claimed a number carried them, hid them the moment somebody
     * narrowed the view to the mailbox, and broke outright for a customer
     * with no thread yet.
     *
     * So a message may now hang off a conversation instead of a thread:
     * exactly one of `thread_id` and `conversation_id` is ever set. Enforced
     * in the model rather than by a check constraint, which SQLite cannot add
     * to an existing table.
     *
     * `channel` goes nullable in the same move, and means what it says —
     * nothing carried this. The core already reads channel only to render and
     * to route a reply, and neither applies to something with no address.
     *
     * Every read that narrows by thread excludes these on its own: a
     * conversation-owned message matches no `thread_id`, so it surfaces only
     * in the merged view, next to notes. Unlike a note it is still a message,
     * so it bumps the queue and counts as unread — the customer did send it.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('thread_id')->nullable()->change();
            $table->string('channel')->nullable()->change();
            $table->foreignId('conversation_id')->nullable()->after('thread_id')
                ->constrained()->cascadeOnDelete();
        });

        // The merged timeline reads a conversation's own messages by id; the
        // thread index above it does not cover them.
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'sent_at']);
        });

        $this->assertPartialIndexes();
    }

    public function down(): void
    {
        // A message with no thread cannot be expressed by the old shape at
        // all, so it goes rather than being filed somewhere it never was.
        DB::table('messages')->whereNull('thread_id')->delete();

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'sent_at']);
            $table->dropConstrainedForeignId('conversation_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('thread_id')->nullable(false)->change();
            $table->string('channel')->nullable(false)->change();
        });

        $this->assertPartialIndexes();
    }

    /**
     * Adding the foreign key above rebuilds `messages` on SQLite, and a
     * rebuild copies indexes without their WHERE clause. None of the partial
     * indexes in this schema live on `messages`, but the rebuild is a table
     * copy inside a schema where four other tables carry real invariants in
     * exactly that form — re-assert them rather than reasoning about which
     * ones a given SQLite version happened to touch.
     */
    private function assertPartialIndexes(): void
    {
        DB::statement('drop index if exists conversations_corporation_id_customer_id_unique');
        DB::statement(
            'create unique index conversations_corporation_id_customer_id_unique
             on conversations (corporation_id, customer_id)
             where customer_id is not null and deleted_at is null'
        );

        DB::statement('drop index if exists identities_corporation_id_address_type_value_unique');
        DB::statement(
            'create unique index identities_corporation_id_address_type_value_unique
             on identities (corporation_id, address_type, value) where deleted_at is null'
        );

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
