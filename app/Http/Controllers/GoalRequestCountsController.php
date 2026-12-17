<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\FormGoalDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GoalRequestCountsController extends Controller
{
    public function __invoke(Request $request, string $site): JsonResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start', 'before_or_equal:today'],
            'forms' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'forms.*' => ['required', 'string', 'distinct', 'max:120', 'regex:/^[a-z0-9_-]+$/D'],
        ]);

        $rows = $this->onlineRequests($request, $site, $data['start'], $data['end'])
            ->whereIn('form_id', $data['forms'])
            ->selectRaw('form_id, DATE(created_at) as received_day, count(*) as submissions')
            ->groupBy('form_id', 'received_day')
            ->get();

        $counts = array_fill_keys($data['forms'], 0);
        $daily = array_fill_keys($data['forms'], []);
        foreach ($rows as $row) {
            $daily[$row->form_id][$row->received_day] = (int) $row->submissions;
            $counts[$row->form_id] += (int) $row->submissions;
        }

        return response()->json([
            'counts' => (object) $counts,
            'daily' => (object) array_map(static fn (array $days) => (object) $days, $daily),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function record(Request $request): JsonResponse
    {
        $site = $request->attributes->get('crm_site');
        abort_unless($site, 403);
        $data = $request->validate([
            'receipt' => ['required', 'string', 'max:128'],
            'outcome' => ['required', 'string', 'in:'.implode(',', FormGoalDelivery::OUTCOMES)],
            'counter' => ['nullable', 'string', 'regex:/^[0-9]{1,20}$/D'],
        ]);
        FormGoalDelivery::record($site->id, $data['receipt'], $data['outcome'], $data['counter'] ?? null);

        return response()->json(['success' => true], 200, ['Cache-Control' => 'no-store']);
    }

    public function daily(Request $request, string $site): JsonResponse
    {
        $data = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'form' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_-]+$/D'],
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'delivery' => ['sometimes', 'string', 'in:all,sent,skipped,unknown'],
            'reason' => ['sometimes', 'prohibited_unless:delivery,skipped', 'string', 'in:'.implode(',', FormGoalDelivery::SKIP_REASONS)],
        ]);

        $filter = $data['delivery'] ?? 'all';
        $query = $this->onlineRequests($request, $site, $data['day'], $data['day'])
            ->where('form_id', $data['form']);

        // Laravel translates the JSON selectors for both MySQL and SQLite.
        $fields = (clone $query)->select([
            'id', 'details->_goal_eligible as eligible', 'details->_goal_delivery as outcome',
            'details->_goal_reason as rejection',
        ]);
        $skipped = FormGoalDelivery::SKIPPED;
        $rejections = FormGoalDelivery::REJECTIONS;
        $slots = implode(',', array_fill(0, count($skipped), '?'));
        $rejectionSlots = implode(',', array_fill(0, count($rejections), '?'));
        $sqlite = DB::getDriverName() === 'sqlite';
        // A single bucket drives the status totals, the reason totals and pagination.
        $classified = DB::query()->fromSub($fields, 'events')->select('id')->selectRaw(
            "CASE WHEN eligible = ? THEN CASE WHEN rejection IN ($rejectionSlots) THEN rejection ELSE 'antibot' END
                  WHEN eligible = ? AND outcome IN ('sent', $slots) THEN outcome
                  ELSE 'unknown' END AS bucket",
            [$sqlite ? 0 : 'false', ...$rejections, $sqlite ? 1 : 'true', ...$skipped]
        );

        return DB::transaction(function () use ($classified, $query, $filter, $data) {
            $groups = DB::query()->fromSub($classified, 'classified')
                ->selectRaw('bucket, count(*) as amount')->groupBy('bucket')->pluck('amount', 'bucket');
            $reasons = $groups->only(FormGoalDelivery::SKIP_REASONS)->map(static fn ($n) => (int) $n);
            $counts = [
                'all' => (int) $groups->sum(),
                'sent' => (int) $groups->get('sent', 0),
                'skipped' => $reasons->sum(),
                'unknown' => (int) $groups->get('unknown', 0),
            ];
            $reason = $data['reason'] ?? null;
            $total = $reason === null ? $counts[$filter] : $reasons->get($reason, 0);
            if ($filter !== 'all') {
                $buckets = $filter === 'skipped' && $reason === null ? FormGoalDelivery::SKIP_REASONS : [$reason ?? $filter];
                $matching = DB::query()->fromSub($classified, 'classified')->whereIn('bucket', $buckets)->select('id');
                $query->whereIn('id', $matching);
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('id')
                ->forPage((int) $data['page'], 25)->get(['id', 'created_at', 'status', 'details']);

            return response()->json([
                'items' => $rows->map(static function ($row) {
                    $delivery = FormGoalDelivery::status($row);
                    unset($row->details);

                    return (array) $row + $delivery;
                }),
                'counts' => $counts,
                'reasons' => (object) $reasons->all(),
                'total' => $total,
                'pages' => max(1, (int) ceil($total / 25)),
            ], 200, ['Cache-Control' => 'private, no-store']);
        });
    }

    private function onlineRequests(Request $request, string $site, string $start, string $end): Builder
    {
        $owner = DB::table('licenses')
            ->where('id', $site)
            ->where('user_id', $request->user()->id)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        abort_unless($owner->exists(), 403);

        // Same Moscow calendar boundaries for the totals and the drill-down.
        $until = CarbonImmutable::parse($end, 'Europe/Moscow')->addDay()->toDateString();

        return DB::table('service_requests')
            ->whereIn('license_id', $owner->select('id'))
            ->where('channel', 'online')
            ->where('created_at', '>=', $start.' 00:00:00')
            ->where('created_at', '<', $until.' 00:00:00');
    }
}
