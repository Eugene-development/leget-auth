<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LeadVisitTicket
{
    public static function issue(string $site, string $id): string
    {
        return $id.'.'.hash_hmac('sha256', "lead-v1:$site:$id", config('forms.context_secret'));
    }

    public static function resolve(string $site, mixed $ticket): ?object
    {
        if (! is_string($ticket) || strlen($ticket) !== 91) {
            return null;
        }
        $id = substr($ticket, 0, 26);
        if (! hash_equals(self::issue($site, $id), $ticket)) {
            return null;
        }

        return DB::table('lead_visits')->where('license_id', $site)->where('id', $id)->where('expires_at', '>', now())->first();
    }
}
