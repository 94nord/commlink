<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tags and the projekter that group them (docs/cases-plan.md, slice 2).
     *
     * One shared pool per corporation. A tag stands alone or belongs to one
     * projekt; archiving the projekt takes its tags out of pickers and
     * filters without taking them off anything.
     *
     * A name is unique within its projekt and among standalone tags. That is
     * checked in the request, not an index: a unique index treats every
     * standalone tag's null `project_id` as distinct, and names compare
     * case-insensitively.
     *
     * `taggables` holds the class name in `taggable_type`, like `events`
     * does — the app has no morph map, and adding one would change how every
     * existing event is written.
     */
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index('corporation_id');
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->index(['corporation_id', 'project_id']);
        });

        Schema::create('taggables', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['tag_id', 'taggable_type', 'taggable_id']);
            $table->index(['taggable_type', 'taggable_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('taggables');
        Schema::drop('tags');
        Schema::drop('projects');
    }
};
