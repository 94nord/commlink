<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A new recipient typed or pasted into a draft is not a customer yet:
     * the customer is created when the invitation is sent, so a draft that is
     * deleted, or never sent, leaves nothing behind in the customer list.
     * Until then the row carries the name and email it will be created from,
     * and customer_id stays null.
     *
     * A row whose email already belongs to a customer is linked to that
     * customer at once (customer_id set) — that creates nothing.
     */
    public function up(): void
    {
        Schema::table('invitation_recipients', function (Blueprint $table) {
            $table->string('name')->nullable()->after('identity_id');
            $table->string('email')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('invitation_recipients', function (Blueprint $table) {
            $table->dropColumn(['name', 'email']);
        });
    }
};
