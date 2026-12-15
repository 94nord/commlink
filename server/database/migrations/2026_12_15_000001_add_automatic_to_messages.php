<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An inbound message nobody wrote — an out-of-office, a "we got your mail".
 * It is kept in the timeline, but it is not the customer saying anything: it
 * does not move the conversation, start an Afventer clock, reopen an archived
 * one, or count as unread (docs/product.md → "First customer and launch
 * scope").
 *
 * A neutral flag rather than something in `channel_data`, because the core is
 * what acts on it; the channel adapter is only what recognises it. No partial
 * indexes live on `messages`, and adding a column is not a table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('automatic')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('automatic');
        });
    }
};
