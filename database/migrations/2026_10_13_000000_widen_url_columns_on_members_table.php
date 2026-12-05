<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // バリデーション側は各URL系カラムをmax:2048で許可しているが、
    // カラム自体がvarchar(255)のままだったため、長いYouTube redirect URL等を
    // 保存しようとするとData too longで保存に失敗していた。カラム長を揃える。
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
        foreach ($this->columns as $column) {
            DB::statement("ALTER TABLE members MODIFY {$column} VARCHAR(2048) NULL");
        }
    }

    public function down(): void
    {
        foreach ($this->columns as $column) {
            DB::statement("ALTER TABLE members MODIFY {$column} VARCHAR(255) NULL");
        }
    }
};
