<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_sections', function (Blueprint $table) {
            // 特別回のgame_genreは実在のゲーム名のことも、イベント名（例:「アルジャン大運動会」）の
            // こともあり同じ欄に混在していた。ゲームジャンルと大会名を別欄に分けるために追加する。
            $table->string('tournament_name')->nullable()->after('game_genre');
        });
    }

    public function down(): void
    {
        Schema::table('archive_sections', function (Blueprint $table) {
            $table->dropColumn('tournament_name');
        });
    }
};
