<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

final class FormGoalEligibility
{
    private const LEGACY_FORM = 'promo2-lead-catcher';

    public static function fromReceipt(object $row): bool
    {
        return (json_decode($row->details ?? '', true)['_goal_eligible'] ?? false) === true;
    }

    public function eligible(Request $request, ?object $site, array $data): bool
    {
        return $this->rejection($request, $site, $data) === null;
    }

    public function rejection(Request $request, ?object $site, array $data): ?string
    {
        $trap = $request->input('company_fax');
        $ip = $request->attributes->get('form_client_ip');
        $form = $data['form_id'] ?? '';
        if (! $site || ! is_string($ip) || ($trap !== null && $trap !== '')
            || IpUtils::checkIp($ip, config('forms.goal_hosting_cidrs'))) {
            return 'antibot';
        }
        $version = $this->ticketVersion($request->input('form_ticket'), $site->domain, $ip, $form);
        $requiresConsent = ! empty($data['consent']) || $form === 'promo1-installment';
        $signals = $this->validSignals($request->input('human_signals'), $version, $requiresConsent);
        if ($signals === null) {
            return $version === null ? 'invalid_ticket' : 'signals';
        }

        $phone = self::phoneVariants((string) ($data['phone'] ?? ''), str_ends_with($form, '-lead-catcher'));
        $email = strtolower(trim($data['email'] ?? ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = '';
        }
        $contract = $form === 'promo1-warranty' ? trim($data['contract_number'] ?? '') : '';
        $application = $form === 'promo1-b2b-partner-registration';
        $qualifies = match (true) {
            $contract !== '', $application => ($signals['application'] ?? null) === true,
            default => ($phone !== [] && ($signals['phone'] ?? null) === true)
                || ($email !== '' && ($signals['email'] ?? null) === true),
        };
        if (! $qualifies || ($phone === [] && $email === '' && $contract === '')) {
            return 'unverified_input';
        }

        // Serialize decisions per license to prevent simultaneous conversions for one contact.
        DB::table('licenses')->where('id', $site->id)->lockForUpdate()->first();
        $recent = DB::table('service_requests')->where('license_id', $site->id)
            ->where('created_at', '>=', now()->subDay());
        if ($contract !== '') {
            $recent->where('form_id', $form)->where('details->contract_number', $contract);
        } else {
            $recent->where(function ($query) use ($phone, $email) {
                if ($phone !== []) {
                    $digits = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '(', ''), ')', ''), '-', '')";
                    $query->whereIn(DB::raw($digits), $phone);
                }
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]);
                }
            });
        }

        return $recent->lockForUpdate()->first(['id']) === null ? null : 'duplicate';
    }

    private static function phoneVariants(string $phone, bool $russianMobile): array
    {
        $international = str_starts_with(trim($phone), '+');
        $phone = preg_replace('/[\s()+-]/', '', trim($phone));
        if ($russianMobile && ! preg_match('/^79[0-9]{9}$/D', $phone)) {
            return [];
        }
        if (! preg_match('/^[1-9][0-9]{6,14}$/D', $phone) || preg_match('/^(\d)\1+$/D', $phone)) {
            return [];
        }

        if (strlen($phone) === 11 && ($phone[0] === '7' || (! $international && $phone[0] === '8'))) {
            $local = substr($phone, 1);
        } elseif (strlen($phone) === 10 && in_array($phone[0], ['3', '4', '8', '9'], true)) {
            $local = $phone;
        } else {
            return [$phone];
        }

        return ['7'.$local, '8'.$local, $local];
    }

    private function ticketVersion(mixed $ticket, string $domain, string $ip, string $form): ?int
    {
        $secret = config('forms.context_secret');
        if (! is_string($ticket) || strlen($ticket) > 512 || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }
        [$payload, $signature] = array_pad(explode('.', $ticket, 2), 2, '');
        $current = hash_equals(hash_hmac('sha256', 'leget-form-goal:v2:'.$payload, $secret), $signature);
        $legacy = ! $current && $form === self::LEGACY_FORM
            && hash_equals(hash_hmac('sha256', 'leget-promo2-lead-catcher:v1:'.$payload, $secret), $signature);
        if (! $current && ! $legacy) {
            return null;
        }
        $data = json_decode(base64_decode(strtr($payload, '-_', '+/'), true) ?: '', true);
        $opened = $data['opened'] ?? null;
        $age = is_int($opened) ? time() - $opened : -1;
        if (($data['domain'] ?? null) !== $domain || ($data['ip'] ?? null) !== $ip
            || ($current && ($data['form'] ?? null) !== $form) || $age < 4 || $age > 1800) {
            return null;
        }

        return $current ? 2 : 1;
    }

    private function validSignals(mixed $raw, ?int $version, bool $consentRequired): ?array
    {
        if ($version === null || ! is_string($raw) || strlen($raw) > 1024) {
            return null;
        }
        $s = json_decode($raw, true);
        if (! is_array($s) || ($s['v'] ?? null) !== $version || ($s['trusted_submit'] ?? null) !== true
            || ($consentRequired && ($s['consent_trusted'] ?? null) !== true)
            || ! is_int($s['ms'] ?? null) || $s['ms'] < 4000 || $s['ms'] > 1_800_000) {
            return null;
        }
        $activated = match ($s['submit_device'] ?? null) {
            'keyboard', 'touch', 'pen' => true,
            'mouse' => ($s['mouse_moved'] ?? null) === true && ($s['off_center'] ?? null) === true,
            default => false,
        };
        if (! $activated) {
            return null;
        }
        if ($version === 1) {
            $s['phone'] = is_int($s['phone_input'] ?? null) && $s['phone_input'] >= 1 && $s['phone_input'] <= 99
                && (($s['typed'] ?? null) === true || ($s['paste'] ?? null) === true
                    || ($s['autofill'] ?? null) === true || ($s['touch_input'] ?? null) === true);
        }

        return $s;
    }
}
