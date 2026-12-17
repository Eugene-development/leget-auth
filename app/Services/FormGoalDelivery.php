<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Browser diagnostics only. Never used for attribution, eligibility or payment. */
final class FormGoalDelivery
{
    public const REJECTIONS = [
        'antibot', 'no_evidence', 'invalid_ticket', 'signals', 'unverified_input', 'duplicate',
    ];

    public const SKIPPED = [
        'disabled', 'no_counter', 'untrusted', 'unmapped', 'paused', 'visit',
        'budget', 'engagement', 'navigation', 'no_tag', 'no_listener',
    ];

    public const SKIP_REASONS = [...self::REJECTIONS, ...self::SKIPPED];

    public const OUTCOMES = ['sent', 'unconfirmed', 'error', ...self::SKIPPED];

    private static function signature(string $site, string $payload): string
    {
        return hash_hmac('sha256', "form-delivery:v1:$site:$payload", config('forms.context_secret'));
    }

    public static function ticket(object $row): ?string
    {
        if (! FormGoalEligibility::fromReceipt($row) || ! $row->license_id || strlen((string) config('forms.context_secret')) < 32) {
            return null;
        }
        $payload = $row->id.'.'.time();

        return $payload.'.'.self::signature($row->license_id, $payload);
    }

    public static function record(string $site, string $ticket, string $outcome, ?string $counter): void
    {
        abort_unless(preg_match('/^([A-Z0-9]{26})\.(\d{10})\.([0-9a-f]{64})$/D', $ticket, $parts), 403);
        [, $id, $issued, $mac] = $parts;
        abort_unless(abs(time() - (int) $issued) <= 600 && hash_equals(self::signature($site, "$id.$issued"), $mac), 403);
        abort_if(in_array($outcome, ['sent', 'unconfirmed'], true) && ! $counter, 422);

        DB::transaction(function () use ($id, $site, $outcome, $counter) {
            $query = DB::table('service_requests')->where('id', $id)->where('license_id', $site)->where('channel', 'online');
            $row = $query->lockForUpdate()->first(['details']);
            abort_unless($row && FormGoalEligibility::fromReceipt($row), 403);
            $details = json_decode($row->details, true, flags: JSON_THROW_ON_ERROR);
            $current = $details['_goal_delivery'] ?? null;
            // Keep the strongest observation if a retry or a late callback arrives.
            $priority = ['sent' => 3, 'unconfirmed' => 2];
            if ($current !== null && ($priority[$current] ?? 1) >= ($priority[$outcome] ?? 1)) {
                return;
            }
            $details['_goal_delivery'] = $outcome;
            $details['_goal_counter'] = $counter;
            $query->update(['details' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }, 3);
    }

    public static function status(object $row): array
    {
        $details = json_decode($row->details ?? '', true);
        $eligible = $details['_goal_eligible'] ?? null;
        if ($eligible === false) {
            $reason = $details['_goal_reason'] ?? null;

            return ['goal_status' => in_array($reason, self::REJECTIONS, true) ? $reason : 'antibot'];
        }
        $outcome = $details['_goal_delivery'] ?? null;
        if ($eligible !== true || ! in_array($outcome, self::OUTCOMES, true)) {
            return ['goal_status' => $eligible === true ? 'eligible_unknown' : 'unknown'];
        }

        return ['goal_status' => $outcome, 'goal_counter' => $details['_goal_counter'] ?? null];
    }
}
