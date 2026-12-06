<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_candidates', function (Blueprint $table) {
            // 参加者欄には載っていたが「同じ時間に別の組で配信していた」として判定案が外した人（設計書11.2）。
            // ポップアップに取り消し線つきで出し、押せば入れられるようにする。
            $table->json('excluded_member_ids')->nullable()->after('participant_member_ids');
        });
    }

    public function down(): void
    {
        Schema::table('archive_candidates', function (Blueprint $table) {
            $table->dropColumn('excluded_member_ids');
        });
    }
};
