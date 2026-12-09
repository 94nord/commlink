<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One customer at one address on one invitation. The visit address is a
     * snapshot: it belongs to this invitation, not to the person, and an
     * erased customer takes it with them (nullable for that reason).
     *
     * The token columns follow upload_links: a sha256 to look the link up by,
     * and the token itself encrypted so the link can be shown again. They are
     * filled in when the invitation is sent.
     */
    public function up(): void
    {
        Schema::create('invitation_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('identity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('address')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->text('token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status')->default('pending');
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['invitation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::drop('invitation_recipients');
    }
};
