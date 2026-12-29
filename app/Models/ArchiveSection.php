<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchiveSection extends Model
{
    /** 企画名の無い特別回の section_title */
    public const SPECIAL_TITLE = '特別回';

    /** 同じ日に、別のゲームをした組ごとに枠を分けられる種類（設計書11.24） */
    public const GROUPABLE_TYPES = ['secondary'];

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

    /**
     * まとめの中の企画名（設計書11.23）。24時間リレーのように、同じ日に企画ごとの区切りを置くときに
     * section_title へ入れる。まとめの区切りでないもの・企画名の無いものは null。
     */
    public function programName(): ?string
    {
        return $this->special_series_id === null ? null : self::normalizeProgramName($this->section_title);
    }

    /** 空と「特別回」は、企画名なしとみなす */
    public static function normalizeProgramName(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' || $name === self::SPECIAL_TITLE ? null : $name;
    }

    // ストリーマー（多対多）
    public function members()
{
    return $this->belongsToMany(Member::class, 'archive_section_member')
        ->withPivot('video_url', 'needs_review', 'review_reason', 'no_stream', 'url_expired', 'members_only')
        ->withTimestamps();
}
}