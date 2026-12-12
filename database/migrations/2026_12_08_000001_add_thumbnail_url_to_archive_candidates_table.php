<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ツイキャスの候補のサムネイル（設計書11.10）。YouTubeの候補は動画IDから作れるので空のまま。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_candidates', function (Blueprint $table) {
            $table->string('thumbnail_url', 2048)->nullable()->after('video_url');
        });
    }

    public function down(): void
    {
        Schema::table('archive_candidates', function (Blueprint $table) {
            $table->dropColumn('thumbnail_url');
        });
    }
};
