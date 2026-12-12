<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 日付をまたぐ特別回の「まとめ」（設計書11.11）。例: アルジャンフェス振り返り雑談。
 * 区切り（ArchiveSection, section_type = 'special'）を実際の配信日ごとに持つ。
 */
class SpecialSeries extends Model
{
    protected $table = 'special_series';

    protected $fillable = ['name', 'game_genre'];

    public function sections()
    {
        return $this->hasMany(ArchiveSection::class, 'special_series_id');
    }
}
