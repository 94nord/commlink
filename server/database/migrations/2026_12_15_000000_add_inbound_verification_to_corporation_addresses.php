<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What it takes to prove a mailbox, per `docs/email-plan.md` decisions 3
     * and 13.
     *
     * A firm keeps its own mailbox and forwards it to an ingest address of
     * ours, so a mailbox now has two halves to prove: that we may send as it
     * (the firm's domain is authenticated — `dns_verified_at`) and that what
     * customers send to it reaches us intact (`forwarding_verified_at`).
     * `verified_at` stays the one flag the rest of the app reads; it is set
     * only when both halves are.
     *
     * `inbound_alias` is the random local part of that ingest address.
     * Random, not the firm's name: a guessable ingest address would let
     * anyone write straight into a firm's inbox.
     *
     * The `forwarding_check_*` columns hold the one round trip in flight:
     * the token the test mail carried, when it went out, and — once it came
     * back — what was wrong with it (an empty list when nothing was).
     */
    public function up(): void
    {
        Schema::table('corporation_addresses', function (Blueprint $table) {
            $table->string('inbound_alias')->nullable();
            $table->timestamp('dns_verified_at')->nullable();
            $table->timestamp('forwarding_verified_at')->nullable();
            $table->string('forwarding_check_token')->nullable();
            $table->timestamp('forwarding_check_sent_at')->nullable();
            $table->json('forwarding_check_result')->nullable();
        });

        $this->backfillAliases();

        $this->assertPartialIndexes();
    }

    public function down(): void
    {
        DB::statement('drop index if exists corporation_addresses_inbound_alias_unique');

        Schema::table('corporation_addresses', function (Blueprint $table) {
            $table->dropColumn([
                'inbound_alias',
                'dns_verified_at',
                'forwarding_verified_at',
                'forwarding_check_token',
                'forwarding_check_sent_at',
                'forwarding_check_result',
            ]);
        });

        // Dropping columns makes SQLite rebuild the table, which loses the
        // WHERE clause of every partial index on it.
        $this->assertPartialIndexes(withAlias: false);
    }

    /**
     * Every mailbox already attached gets somewhere to be forwarded to.
     *
     * One already verified keeps working: its stamp is read as both halves
     * proved, so `verified_at` stays consistent with the rule that derives it
     * from them. Re-running the check is what would take it away.
     */
    private function backfillAliases(): void
    {
        $addresses = DB::table('corporation_addresses')
            ->where('address_type', 'email')
            ->whereNull('inbound_alias')
            ->get(['id', 'verified_at']);

        foreach ($addresses as $address) {
            DB::table('corporation_addresses')
                ->where('id', $address->id)
                ->update([
                    'inbound_alias' => bin2hex(random_bytes(8)),
                    'dns_verified_at' => $address->verified_at,
                    'forwarding_verified_at' => $address->verified_at,
                ]);
        }
    }

    /**
     * The original two invariants, re-asserted (see the SQLite trap in
     * CLAUDE.md and `2026_08_24_000005`), plus the new one: an alias names
     * exactly one live address, since inbound is routed by it.
     */
    private function assertPartialIndexes(bool $withAlias = true): void
    {
        DB::statement('drop index if exists corporation_addresses_primary_unique');
        DB::statement(
            'create unique index corporation_addresses_primary_unique
             on corporation_addresses (corporation_id, address_type)
             where is_primary and deleted_at is null'
        );

        DB::statement('drop index if exists corporation_addresses_address_type_value_unique');
        DB::statement(
            'create unique index corporation_addresses_address_type_value_unique
             on corporation_addresses (address_type, value)
             where deleted_at is null'
        );

        if ($withAlias) {
            DB::statement('drop index if exists corporation_addresses_inbound_alias_unique');
            DB::statement(
                'create unique index corporation_addresses_inbound_alias_unique
                 on corporation_addresses (inbound_alias)
                 where deleted_at is null'
            );
        }
    }
};
