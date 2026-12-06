<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 収集ツールが見つけた「候補」の置き場（設計書11.1）。
        // 確定データ（archive_section_member）とは分け、人が日別編集画面で保存したものだけが確定になる。
        Schema::create('archive_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('video_id', 32)->unique();
            $table->date('event_date')->index();
            // pre / primary / secondary / third / fourth / special。null は時間帯外。
            $table->string('section_type')->nullable();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->string('duration', 16)->nullable();
            $table->string('title', 512);
            $table->string('video_url', 2048);
            $table->string('matched_in', 32)->nullable();
            $table->string('proposal', 16)->nullable();
            $table->text('flags')->nullable();
            $table->text('reasons')->nullable();
            $table->json('participant_member_ids')->nullable();
            $table->text('unknown_participants')->nullable();
            // pending（未判定）/ approved（承認）/ rejected（却下）/ held（保留）
            $table->string('status', 16)->default('pending')->index();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_candidates');
    }
};
