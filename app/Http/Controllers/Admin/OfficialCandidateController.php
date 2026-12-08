<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OfficialVideoCandidate;
use App\Models\Onedayarchive;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 公式編集動画の候補（設計書11.9）。日別編集画面のポップアップからの却下と、過去分の一覧・まとめて承認。
 */
class OfficialCandidateController extends Controller
{
    /** 却下・未判定に戻す（承認は日別編集画面の保存か、一覧のまとめて承認でだけ付く）。 */
    public function updateStatus(Request $request, OfficialVideoCandidate $candidate)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:' . OfficialVideoCandidate::STATUS_PENDING . ',' . OfficialVideoCandidate::STATUS_REJECTED],
        ]);

        $candidate->status = $validated['status'];
        $candidate->decided_at = $validated['status'] === OfficialVideoCandidate::STATUS_PENDING ? null : now();
        $candidate->save();

        return response()->json(['status' => $candidate->status]);
    }

    /**
     * 過去分の一覧。公式編集動画の欄が空の日に、未判定の候補がある日を並べる。
     */
    public function index()
    {
        $days = $this->emptyDaysWithCandidates();

        return view('admin.archives.official-candidates', [
            'days' => $days,
            'bulkCount' => $days->where('bulk', true)->count(),
        ]);
    }

    /**
     * まとめて承認。チェックした日の候補を、その日の空の欄に入れる。
     * 画面を開いた後に変わっていてもよいように、ここで条件（空の欄・その日の候補が生配信でない1本だけ）をもう一度確かめる。
     */
    public function bulkApprove(Request $request)
    {
        $validated = $request->validate([
            'candidate_ids' => ['required', 'array', 'min:1'],
            'candidate_ids.*' => ['integer'],
        ]);

        $bulkIds = $this->emptyDaysWithCandidates()->where('bulk', true)
            ->map(fn (array $day) => $day['candidates'][0]['id']);
        $ids = collect($validated['candidate_ids'])->map(fn ($id) => (int) $id)->intersect($bulkIds);
        $skipped = count($validated['candidate_ids']) - $ids->count();

        $approved = 0;
        DB::transaction(function () use ($ids, &$approved) {
            foreach (OfficialVideoCandidate::whereIn('id', $ids)->get() as $candidate) {
                $date = $candidate->candidate_date->toDateString();
                $archive = Onedayarchive::firstOrNew(['event_date' => $date]);
                if (!$archive->exists) {
                    // 日別編集画面で新しい日を開いたときと同じ初期値
                    $archive->official_title = '';
                    $archive->official_video_url = '';
                    $archive->thumbnail_url = '';
                    $archive->description = '';
                }
                $archive->official_edited_title = $candidate->title;
                $archive->official_edited_video_url = $candidate->video_url;
                $archive->save();

                $candidate->status = OfficialVideoCandidate::STATUS_APPROVED;
                $candidate->decided_at = now();
                $candidate->save();
                $approved++;
            }
        });

        $message = "{$approved}日分の公式編集動画を入れました。";
        if ($skipped > 0) {
            $message .= "（{$skipped}件は、欄が埋まったか候補が変わったので入れませんでした）";
        }

        return redirect()->route('admin.archives.official-candidates.index')->with('success', $message);
    }

    /**
     * 公式編集動画の欄が空で、却下していない未判定の候補がある日。
     * bulk: その日の候補（却下を除く）が生配信・プレミアでない1本だけなら true（まとめて承認できる）。
     */
    private function emptyDaysWithCandidates(): Collection
    {
        $candidates = OfficialVideoCandidate::where('status', '!=', OfficialVideoCandidate::STATUS_REJECTED)
            ->orderBy('published_at')
            ->get()
            ->groupBy(fn (OfficialVideoCandidate $c) => $c->candidate_date->toDateString());

        $filled = Onedayarchive::whereIn('event_date', $candidates->keys())
            ->where('official_edited_video_url', '!=', '')
            ->whereNotNull('official_edited_video_url')
            ->pluck('event_date')
            ->map(fn ($date) => substr((string) $date, 0, 10))
            ->flip();

        return $candidates
            ->reject(fn ($list, string $date) => isset($filled[$date]))
            ->filter(fn (Collection $list) => $list->contains('status', OfficialVideoCandidate::STATUS_PENDING))
            ->map(fn (Collection $list, string $date) => [
                'date' => $date,
                'candidates' => $list->map->toView()->values()->all(),
                'bulk' => $list->count() === 1 && !$list->first()->is_live,
            ])
            ->sortKeysDesc()
            ->values();
    }
}
