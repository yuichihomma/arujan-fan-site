<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 日付をまたぐ特別回の「まとめ」（設計書11.11）。
 * 特別回の区切りは実際の配信日ごとに作り、special_series_id で同じまとめを結ぶ。
 * special_series_id が空の特別回は、今までどおりの1日だけの特別回。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('special_series', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('game_genre')->default('');
            $table->timestamps();
        });

        Schema::table('archive_sections', function (Blueprint $table) {
            $table->foreignId('special_series_id')->nullable()->after('section_type')
                ->constrained('special_series')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('archive_sections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('special_series_id');
        });
        Schema::dropIfExists('special_series');
    }
};
