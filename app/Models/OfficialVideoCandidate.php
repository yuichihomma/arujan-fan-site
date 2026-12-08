<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 公式チャンネルの動画1本。投稿された日の「公式編集動画」の候補（設計書11.9）。確定データではない。
 */
class OfficialVideoCandidate extends Model
{
    public const STATUS_PENDING = ArchiveCandidate::STATUS_PENDING;
    public const STATUS_APPROVED = ArchiveCandidate::STATUS_APPROVED;
    public const STATUS_REJECTED = ArchiveCandidate::STATUS_REJECTED;

    protected $fillable = [
        'video_id',
        'candidate_date',
        'published_at',
        'title',
        'video_url',
        'duration_seconds',
        'is_live',
    ];

    protected $casts = [
        'candidate_date' => 'date:Y-m-d',
        'published_at' => 'datetime',
        'is_live' => 'boolean',
        'decided_at' => 'datetime',
    ];

    /** 日別編集画面・一覧画面に渡す形。 */
    public function toView(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'video_url' => $this->video_url,
            'video_id' => $this->video_id,
            'published_at' => $this->published_at->timezone('Asia/Tokyo')->format('Y-m-d H:i'),
            'duration' => $this->duration_seconds === null ? '' : gmdate($this->duration_seconds >= 3600 ? 'G:i:s' : 'i:s', $this->duration_seconds),
            'is_live' => $this->is_live,
            'status' => $this->status,
        ];
    }
}
