<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A staff-only annotation on a conversation — never sent to the
     * customer, never routed through a channel. Unlike Message this is
     * mutable: a note can be edited or deleted by any staff member, the
     * same "everyone's an admin" rule that already governs who may write to
     * a conversation.
     *
     * user_id is nullable so a deleted staff account doesn't take the note's
     * history with it, matching messages.user_id.
     */
    public function up(): void
    {
        Schema::create('conversation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::drop('conversation_notes');
    }
};
