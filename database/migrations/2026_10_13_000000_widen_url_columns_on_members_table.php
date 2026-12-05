<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // バリデーション側は各URL系カラムをmax:2048で許可しているが、
    // カラム自体がvarchar(255)のままだったため、長いYouTube redirect URL等を
    // 保存しようとするとData too longで保存に失敗していた。カラム長を揃える。
    // （ALTER TABLE ... MODIFY はMySQL専用で、テスト用のSQLiteでは失敗するため
    // スキーマビルダーのchange()を使う。MySQL上の結果は同じvarchar(2048) NULL）
    private array $columns = [
        'avatar',
        'youtube_url',
        'x_url',
        'twitch_url',
        'other_url',
        'arujan_youtube_url',
    ];

    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            foreach ($this->columns as $column) {
                $table->string($column, 2048)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            foreach ($this->columns as $column) {
                $table->string($column, 255)->nullable()->change();
            }
        });
    }
};
