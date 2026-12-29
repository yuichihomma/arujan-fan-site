<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Onedayarchive extends Model
{
    protected $fillable = [
        'event_date',
        'no_stream',
        'status',
        'title',
        'official_title',
        'official_video_url',
        'official_edited_title',
        'official_edited_video_url',
        'thumbnail_url',
        'description',
    ];

    public function sections()
    {
        // 同じ種類の枠が2つ以上ある日（設計書11.24）に、いつも先に登録した枠が先頭に来るようにする
        return $this->hasMany(ArchiveSection::class)->orderBy('archive_sections.id');
    }

    /**
     * 同じ種類の枠を、登録した順に返す。先頭が1組目（設計書11.24）。
     *
     * @return Collection<int, ArchiveSection>
     */
    public function groupsOf(string $type): Collection
    {
        return $this->sections->where('section_type', $type)->values();
    }

    /** その種類の枠が、2つ以上の組に分かれているか（設計書11.24） */
    public function isSplit(string $type): bool
    {
        return $this->groupsOf($type)->count() > 1;
    }

    /**
     * 特別回以外（0次会〜4次会）に実データ（参加メンバー）があるかどうか。
     * 特別回登録時に、通常アーカイブとして使われている日付を弾くために使う。
     */
    public function hasNonSpecialContent(): bool
    {
        return $this->sections()
            ->where('section_type', '!=', 'special')
            ->whereHas('members')
            ->exists();
    }
}
