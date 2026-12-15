<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The provider domain a mailbox sends through, when it is not the address's
 * own. Mailgun has firms add a subdomain — `mg.firma.dk` — so their real
 * domain's MX and SPF stay untouched, and that subdomain then sends as
 * `kontakt@firma.dk`; DKIM and the bounce address sit on the subdomain and
 * DMARC aligns on the shared organisational domain. Null means the
 * address's own domain sends (docs/email-plan.md decision 3).
 *
 * Adding a column is not a table rebuild. Dropping one is, on SQLite, which
 * copies indexes without their WHERE clause — so `down()` re-asserts the
 * partial indexes this table carries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('corporation_addresses', function (Blueprint $table) {
            $table->string('sending_domain')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('corporation_addresses', function (Blueprint $table) {
            $table->dropColumn('sending_domain');
        });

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

        DB::statement('drop index if exists corporation_addresses_inbound_alias_unique');
        DB::statement(
            'create unique index corporation_addresses_inbound_alias_unique
             on corporation_addresses (inbound_alias)
             where deleted_at is null'
        );
    }
};
