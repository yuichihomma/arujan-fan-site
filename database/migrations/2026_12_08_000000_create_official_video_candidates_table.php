<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 公式チャンネルの動画の候補（設計書11.9）。確定データ（onedayarchives の公式編集動画の欄）とは別に置く。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('official_video_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('video_id', 32)->unique();
            $table->date('candidate_date')->index(); // 投稿された日（日本時間）
            $table->dateTime('published_at');
            $table->string('title');
            $table->string('video_url');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->boolean('is_live')->default(false); // 生配信・プレミア公開
            $table->string('status', 16)->default('pending');
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('official_video_candidates');
    }
};
