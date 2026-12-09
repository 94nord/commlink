<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An invitation (docs/invitations-plan.md): content sent to one or more
     * recipients, each of whom answers through a personal link. What the link
     * asks them to do is the action — booking a time is the first one.
     *
     * The content columns are nullable because a draft is saved as it is
     * written; sending is what requires them.
     */
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('action')->default('booking');
            $table->string('subject')->nullable();
            $table->text('body_html')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['corporation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::drop('invitations');
    }
};
