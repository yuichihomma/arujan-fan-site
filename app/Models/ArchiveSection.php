<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchiveSection extends Model
{
    protected $fillable = [
        'onedayarchive_id',
        'section_type',
        'special_series_id',
        'game_genre',
        'tournament_name',
        'section_title',
    ];

    // 親（1日アーカイブ）その日の配信のアーカイブ
    public function onedayarchive()
    {
        return $this->belongsTo(Onedayarchive::class);
    }

    // 日付をまたぐ特別回のまとめ（設計書11.11）。空なら1日だけの特別回か、通常の区切り
    public function specialSeries()
    {
        return $this->belongsTo(SpecialSeries::class, 'special_series_id');
    }

    // ストリーマー（多対多）
    public function members()
{
    return $this->belongsToMany(Member::class, 'archive_section_member')
        ->withPivot('video_url', 'needs_review', 'review_reason', 'no_stream', 'url_expired', 'members_only')
        ->withTimestamps();
}
}