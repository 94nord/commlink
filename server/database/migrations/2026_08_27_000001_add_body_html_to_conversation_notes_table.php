<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The rich form of a note, where the TipTap editor produced one — same
     * shape as messages.body_html, sanitized on write with the same
     * HtmlSanitizer.
     */
    public function up(): void
    {
        Schema::table('conversation_notes', function (Blueprint $table) {
            $table->text('body_html')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_notes', function (Blueprint $table) {
            $table->dropColumn('body_html');
        });
    }
};
