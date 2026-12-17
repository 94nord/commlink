<?php

use App\Enums\TagColor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every tag gets a colour of its own, so tags are told apart at a
     * glance. Existing ones are dealt round the palette, per firm.
     */
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->string('color', 16)->default(TagColor::Blue->value)->after('name');
        });

        $palette = array_map(fn (TagColor $color) => $color->value, TagColor::cases());

        DB::table('tags')->orderBy('corporation_id')->orderBy('id')->get(['id', 'corporation_id'])
            ->groupBy('corporation_id')
            ->each(fn ($tags) => $tags->values()->each(
                fn ($tag, $index) => DB::table('tags')->where('id', $tag->id)->update(['color' => $palette[$index % count($palette)]]),
            ));
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }
};
