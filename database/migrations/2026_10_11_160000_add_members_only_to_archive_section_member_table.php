<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('archive_section_member', function (Blueprint $table) {
            // 配信はしたが、本人チャンネルのメンバー限定公開のためURLを提示できない
            // （YouTube Data APIの通常アクセスでは裏付け確認も不可能）ことを確認済みであることを表す。
            // no_stream（配信自体が無かった）・url_expired（VOD自体が消えた）とは区別する。
            $table->boolean('members_only')->default(false)->after('url_expired');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('archive_section_member', function (Blueprint $table) {
            $table->dropColumn('members_only');
        });
    }
};
