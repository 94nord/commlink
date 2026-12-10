<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a recipient's invitation went out, and why it did not when it
     * failed — a failed send is shown to the firm, never left silent in a
     * jobs table (slice 4 of docs/invitations-plan.md).
     */
    public function up(): void
    {
        Schema::table('invitation_recipients', function (Blueprint $table) {
            $table->timestamp('sent_at')->nullable();
            $table->string('failure')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invitation_recipients', function (Blueprint $table) {
            $table->dropColumn(['sent_at', 'failure']);
        });
    }
};
