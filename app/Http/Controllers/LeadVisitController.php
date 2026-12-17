<?php

namespace App\Http\Controllers;

use App\Services\FormSiteContext;
use App\Services\LeadVisitTicket;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadVisitController
{
    public function __invoke(Request $r, FormSiteContext $context)
    {
        $site = $context->resolve($r);
        abort_unless($site && empty($site->deleted_at), 403);
        if ($r->has('ticket')) {
            $visit = LeadVisitTicket::resolve($site->id, $r->input('ticket'));
            abort_unless($visit, 403);
            $v = $r->validate(['client' => 'required|string|regex:/^\d{1,128}$/D']);
            DB::table('lead_visits')->where('license_id', $site->id)->where('id', $visit->id)->whereNull('client_id')->update(['client_id' => $v['client']]);

            return ['ok' => true];
        }
        $settings = DB::table('growth_metrika_settings')->where('license_id', $site->id)->first();
        $config = json_decode($settings?->lead_config ?? '{}', true);
        if (($config['mode'] ?? 'off') === 'off' || $r->input('counter') !== $settings->counter_id) {
            return ['enabled' => false];
        }
        $v = $r->validate(['visitor' => 'required|uuid', 'entry' => 'required|string|max:2048', 'yclid' => 'nullable|string|regex:/^\d{1,128}$/D',
            'campaign' => 'nullable|array:utm_source,utm_medium,utm_campaign,utm_content,utm_term,campaign_id,group_id,ad_id', 'campaign.*' => 'string|max:120|regex:/^[\pL\pN _.-]+$/uD']);
        $visitor = hash_hmac('sha256', $site->id.$v['visitor'], config('forms.context_secret'));

        return DB::transaction(function () use ($site, $settings, $config, $v, $visitor) {
            DB::table('licenses')->where('id', $site->id)->lockForUpdate()->first();
            $q = DB::table('lead_visits')->where('license_id', $site->id);
            $visit = (clone $q)->where('visitor', $visitor)->where('counter_id', $settings->counter_id)->where('expires_at', '>', now())->orderByDesc('id')->first();
            if (! $visit || (! empty($v['yclid']) && $visit->yclid !== $v['yclid'])) {
                $path = explode('?', explode('#', $v['entry'])[0])[0];
                $visit = (object) ['id' => (string) Str::ulid(), 'license_id' => $site->id, 'counter_id' => $settings->counter_id, 'visitor' => $visitor, 'code' => null,
                    'entry' => preg_match('~^/[\pL\pN/_-]{0,254}$~uD', $path) ? $path : '/', 'campaign' => json_encode($v['campaign'] ?? []), 'yclid' => $v['yclid'] ?? null, 'created_at' => now(), 'expires_at' => now()->addDays(21)];
                if ($config['show_code'] ?? false) {
                    for ($attempt = 0; $attempt < 16; $attempt++) {
                        $code = sprintf('%06d', random_int(0, 999999));
                        if (! (clone $q)->where('code', $code)->exists()) {
                            $visit->code = $code;
                            break;
                        }
                    }
                }
                $q->insert((array) $visit);
            }
            $offer = ($config['offer'] ?? null) && now()->between($config['start'], $config['end']);

            return ['ticket' => LeadVisitTicket::issue($site->id, $visit->id), 'code' => ($config['show_code'] ?? false) ? $visit->code : null, 'style' => $config['code_style'] ?? 'plain', 'offer' => $offer ? $config['offer'] : null, 'offer_end' => $offer ? $config['end'] : null, 'expires_at' => CarbonImmutable::parse($visit->expires_at)->toIso8601String()];
        }, 3);
    }
}
