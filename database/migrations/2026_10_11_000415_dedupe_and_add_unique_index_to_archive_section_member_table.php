<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // (archive_section_id, member_id)に一意制約が無かったため、二重送信等で
        // 同じ参加者が同じセクションに複数回登録されるケースが発生していた。
        // 制約を張る前に、既存の重複ペアをvideo_urlがある行優先・無ければid最小の行優先で
        // 1件だけ残して解消する。
        DB::table('archive_section_member')
            ->select('archive_section_id', 'member_id')
            ->groupBy('archive_section_id', 'member_id')
            ->havingRaw('count(*) > 1')
            ->get()
            ->each(function ($pair) {
                $rows = DB::table('archive_section_member')
                    ->where('archive_section_id', $pair->archive_section_id)
                    ->where('member_id', $pair->member_id)
                    ->orderByRaw("(video_url is not null and video_url != '') desc")
                    ->orderBy('id')
                    ->get();

                $keepId = $rows->first()->id;

                DB::table('archive_section_member')
                    ->where('archive_section_id', $pair->archive_section_id)
                    ->where('member_id', $pair->member_id)
                    ->where('id', '!=', $keepId)
                    ->delete();
            });

        Schema::table('archive_section_member', function (Blueprint $table) {
            $table->unique(['archive_section_id', 'member_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('archive_section_member', function (Blueprint $table) {
            $table->dropUnique(['archive_section_id', 'member_id']);
        });
    }
};
