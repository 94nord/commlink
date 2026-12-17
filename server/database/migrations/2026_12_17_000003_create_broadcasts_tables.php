<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Udsendelser (docs/cases-plan.md, decisions 16–22): one email per
     * recipient, stored so "who got it, who replied, who failed" can be
     * answered. A broadcast is a draft until `sent_at` is set; its recipient
     * rows are frozen when the draft is made, and shown before sending.
     */
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // customers | case_files
            $table->string('audience');
            // The tag it went to, and its name then: a tag renamed or
            // deleted later must not rewrite what this was sent to.
            $table->foreignId('tag_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tag_name');
            $table->string('subject')->default('');
            $table->text('body_html')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['corporation_id', 'sent_at']);
        });

        Schema::create('broadcast_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_file_id')->nullable()->constrained()->nullOnDelete();
            // The address it goes to; null means the person has no email and
            // the row is skipped.
            $table->foreignId('identity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            // pending | sent | failed | skipped
            $table->string('status');
            $table->string('failure')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamps();

            $table->index('message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_recipients');
        Schema::dropIfExists('broadcasts');
    }
};
