<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 収集ツールが見つけた候補の動画1本（設計書11章）。確定データではない。
 */
class ArchiveCandidate extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_HELD = 'held';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => '未判定',
        self::STATUS_APPROVED => '承認',
        self::STATUS_REJECTED => '却下',
        self::STATUS_HELD => '保留',
    ];

    protected $fillable = [
        'video_id',
        'event_date',
        'section_type',
        'member_id',
        'started_at',
        'duration',
        'title',
        'video_url',
        'matched_in',
        'proposal',
        'flags',
        'reasons',
        'participant_member_ids',
        'excluded_member_ids',
        'unknown_participants',
        'status',
        'decided_at',
    ];

    protected $casts = [
        'event_date' => 'date:Y-m-d',
        'started_at' => 'datetime',
        'decided_at' => 'datetime',
        'participant_member_ids' => 'array',
        'excluded_member_ids' => 'array',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }
}
