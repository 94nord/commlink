<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The firm's footer on outgoing email — one for the whole firm, edited by
 * an admin: sanitized HTML, shown in the composer under every email reply
 * and put under every invitation and confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('corporations', function (Blueprint $table) {
            $table->text('email_footer_html')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('corporations', function (Blueprint $table) {
            $table->dropColumn('email_footer_html');
        });
    }
};
