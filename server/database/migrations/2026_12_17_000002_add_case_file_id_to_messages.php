<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The sag a message is about (docs/cases-plan.md, decision 12). On the
     * message, not the conversation — a customer can have several open
     * sager — and not the thread, since SMS has one thread per number.
     *
     * `messages` carries no partial unique index, so the SQLite rebuild a
     * new foreign key causes in PHPUnit loses nothing.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('case_file_id')->nullable()->after('conversation_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('case_file_id');
        });
    }
};
