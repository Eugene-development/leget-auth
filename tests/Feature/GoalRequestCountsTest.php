<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\FormTestCase;

final class GoalRequestCountsTest extends FormTestCase
{
    private User $owner;
    private string $site;
    private string $url;
    private array $payload = [
        'start' => '2024-02-28', 'end' => '2024-02-29',
        'forms' => ['promo1-contact', 'promo1-vacancy', 'promo1-warranty'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('licenses', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'test']);
        $this->site = (string) Str::ulid();
        $this->url = "/api/goals/{$this->site}/request-counts";
        DB::table('licenses')->insert(['id' => $this->site, 'domain' => 'site.test', 'user_id' => $this->owner->id]);
    }

    public function test_only_online_rows_of_the_selected_forms_site_and_dates_are_counted(): void
    {
        $other = (string) Str::ulid();
        DB::table('licenses')->insert(['id' => $other, 'domain' => 'other.test', 'user_id' => $this->owner->id]);
        $insert = function (array $changes) {
            DB::table('service_requests')->insert($changes + [
                'id' => (string) Str::ulid(), 'license_id' => $this->site,
                'form_id' => 'promo1-contact', 'service_type' => 'contact', 'channel' => 'online',
                'created_at' => '2024-02-28 00:00:00', 'name' => 'Private', 'phone' => '123',
            ]);
        };
        $insert(['mail_status' => 'failed', 'details' => '{"_goal_eligible":false}']);
        $insert(['created_at' => '2024-02-29 23:59:59']);
        $insert(['created_at' => '2024-02-29 00:00:00']);
        $insert(['form_id' => 'promo1-vacancy']);
        $insert(['created_at' => '2024-03-01 00:00:00']);
        $insert(['created_at' => '2024-02-27 23:59:59']);
        $insert(['channel' => 'offline']);
        $insert(['license_id' => $other]);
        $insert(['license_id' => null]);
        $insert(['form_id' => 'other']);

        $this->actingAs($this->owner, 'api')->postJson($this->url, $this->payload)
            ->assertOk()->assertExactJson([
                'counts' => ['promo1-contact' => 3, 'promo1-vacancy' => 1, 'promo1-warranty' => 0],
                'daily' => [
                    'promo1-contact' => ['2024-02-28' => 1, '2024-02-29' => 2],
                    'promo1-vacancy' => ['2024-02-28' => 1],
                    'promo1-warranty' => [],
                ],
            ]);
    }

    public function test_daily_rows_are_private_paginated_and_match_the_counts(): void
    {
        $url = "/api/goals/{$this->site}/requests";
        $filter = ['day' => '2024-02-29', 'form' => 'promo1-contact', 'page' => 1];
        $this->postJson($url, $filter)->assertUnauthorized();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'test']);
        $this->actingAs($other, 'api')->postJson($url, $filter)->assertForbidden();
        $this->actingAs($this->owner, 'api');
        $this->postJson($url, ['day' => '2024-02-30'] + $filter)->assertUnprocessable();
        $second = (string) Str::ulid();
        DB::table('licenses')->insert(['id' => $second, 'domain' => 'other.test', 'user_id' => $this->owner->id]);
        $insert = function (array $changes = []) {
            $id = (string) Str::ulid();
            DB::table('service_requests')->insert($changes + [
                'id' => $id, 'license_id' => $this->site, 'form_id' => 'promo1-contact',
                'service_type' => 'contact', 'channel' => 'online', 'status' => 'new',
                'created_at' => '2024-02-29 12:00:00', 'name' => 'Private', 'phone' => '123',
            ]);

            return $id;
        };
        $first = $insert(['created_at' => '2024-02-29 00:00:00']);
        for ($i = 0; $i < 24; $i++) {
            $insert();
        }
        $last = $insert(['created_at' => '2024-02-29 23:59:59']);
        $insert(['created_at' => '2024-03-01 00:00:00']);
        $insert(['license_id' => $second]);
        $insert(['channel' => 'offline']);
        $insert(['form_id' => 'promo1-vacancy']);
        $this->postJson($url, $filter)->assertOk()->assertJsonCount(25, 'items')
            ->assertJsonPath('total', 26)->assertJsonPath('pages', 2)
            ->assertJsonPath('items.0.id', $last)->assertJsonMissingPath('items.0.phone')
            ->assertJsonMissingPath('items.0.name');
        $this->postJson($url, ['page' => 2] + $filter)->assertExactJson([
            'items' => [['id' => $first, 'goal_status' => 'unknown', 'created_at' => '2024-02-29 00:00:00', 'status' => 'new']],
            'counts' => ['all' => 26, 'sent' => 0, 'skipped' => 0, 'unknown' => 26],
            'reasons' => [], 'total' => 26, 'pages' => 2,
        ]);
        $this->postJson($url, ['day' => '2024-02-28'] + $filter)->assertJsonPath('total', 0);
        DB::table('licenses')->update(['is_active' => false]);
        $this->postJson($url, $filter)->assertForbidden();
    }

    public function test_delivery_filters_before_pagination_and_keeps_all_day_counts(): void
    {
        $url = "/api/goals/{$this->site}/requests";
        $filter = ['day' => '2024-02-29', 'form' => 'promo1-contact', 'page' => 1];
        $this->actingAs($this->owner, 'api');
        $load = fn ($key, $page = 1) => $this->postJson($url, ['delivery' => $key, 'page' => $page] + $filter);
        $load('new')->assertUnprocessable();
        $insert = function ($details) {
            DB::table('service_requests')->insert([
                'id' => (string) Str::ulid(), 'license_id' => $this->site, 'form_id' => 'promo1-contact',
                'service_type' => 'contact', 'channel' => 'online', 'status' => 'new',
                'created_at' => '2024-02-29 12:00:00', 'name' => 'Private', 'phone' => '123',
                'details' => json_encode($details),
            ]);
        };
        $load('sent')->assertJsonPath('counts.sent', 0)->assertJsonPath('pages', 1);
        for ($i = 0; $i < 26; $i++) {
            $insert(['_goal_eligible' => true, '_goal_delivery' => 'sent']);
        }
        $insert(['_goal_eligible' => false, '_goal_reason' => 'duplicate']);
        $insert(['_goal_eligible' => false]);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'paused']);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'error']);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'unconfirmed']);
        $insert(['_goal_eligible' => true]);
        $insert([]);
        $counts = ['all' => 33, 'sent' => 26, 'skipped' => 3, 'unknown' => 4];
        foreach ($counts as $key => $total) {
            $load($key)->assertOk()->assertJsonPath('counts', $counts)->assertJsonPath('total', $total);
        }
        $load('sent', 2)->assertJsonCount(1, 'items')->assertJsonPath('items.0.goal_status', 'sent');
        $this->assertEqualsCanonicalizing(['duplicate', 'antibot', 'paused'], $load('skipped')->json('items.*.goal_status'));
        $this->assertEqualsCanonicalizing(['error', 'unconfirmed', 'eligible_unknown', 'unknown'], $load('unknown')->json('items.*.goal_status'));
    }

    public function test_reason_counts_span_pages_and_preserve_the_other_statuses(): void
    {
        $url = "/api/goals/{$this->site}/requests";
        $filter = ['day' => '2024-02-29', 'form' => 'promo1-contact', 'page' => 1, 'delivery' => 'skipped'];
        $this->actingAs($this->owner, 'api');
        $insert = function (array $details) {
            DB::table('service_requests')->insert([
                'id' => (string) Str::ulid(), 'license_id' => $this->site, 'form_id' => 'promo1-contact',
                'service_type' => 'contact', 'channel' => 'online', 'status' => 'new',
                'created_at' => '2024-02-29 12:00:00', 'name' => 'Private', 'phone' => '123',
                'details' => json_encode($details),
            ]);
        };
        for ($i = 0; $i < 26; $i++) {
            $insert(['_goal_eligible' => false, '_goal_reason' => 'duplicate']);
        }
        $insert(['_goal_eligible' => false]);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'paused']);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'sent']);
        $insert(['_goal_eligible' => true, '_goal_delivery' => 'error']);
        $load = fn ($changes) => $this->postJson($url, $changes + $filter);
        $load(['reason' => 'sent'])->assertUnprocessable();
        $load(['reason' => 'duplicate', 'delivery' => 'unknown'])->assertUnprocessable();
        $load([])->assertJsonPath('total', 28)->assertJsonPath('counts.all', 30);
        $load(['reason' => 'duplicate', 'page' => 2])->assertJsonPath('total', 26)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.goal_status', 'duplicate');
        $load(['reason' => 'paused'])->assertJsonPath('total', 1)->assertJsonPath('counts.skipped', 28)
            ->assertJsonPath('items.0.goal_status', 'paused')->assertJsonPath('pages', 1)
            ->assertJson(['reasons' => ['duplicate' => 26, 'paused' => 1, 'antibot' => 1]]);
        $load(['reason' => 'antibot'])->assertJsonPath('items.0.goal_status', 'antibot');
        $load(['reason' => 'no_tag'])->assertJsonCount(0, 'items')->assertJsonPath('total', 0);
    }

    public function test_delivery_is_bound_to_the_accepted_request_and_late_confirmation_wins(): void
    {
        $ip = '192.0.2.3';
        $context = $this->signedFormContext('site.test', $ip);
        $form = 'promo1-lead-catcher';
        $body = [
            'service_type' => 'consultation', 'phone' => '+79161234567', 'consent' => '1',
            'form_id' => $form, 'submission_key' => (string) Str::uuid(),
        ] + $this->formGoalEvidence($form, 'site.test', $ip, ['phone' => true, 'consent_trusted' => true]);
        $receipt = $this->postJson('/api/notify/service-request', $body, $context)
            ->assertSuccessful()->assertJsonPath('goal_eligible', true)->json('goal_receipt');
        $this->assertIsString($receipt);
        $this->actingAs($this->owner, 'api');
        $list = fn () => $this->postJson("/api/goals/{$this->site}/requests", [
            'form' => $form, 'day' => today()->toDateString(), 'page' => 1,
        ])->assertOk()->assertJsonMissingPath('items.0.details');
        $list()->assertJsonPath('items.0.goal_status', 'eligible_unknown');
        $url = '/api/track/form-goal';
        $report = ['receipt' => $receipt, 'outcome' => 'sent', 'counter' => '123'];
        $this->postJson($url, $report)->assertForbidden();
        $this->postJson($url, ['receipt' => $receipt.'x'] + $report, $context)->assertForbidden();
        DB::table('licenses')->insert(['id' => (string) Str::ulid(), 'domain' => 'other.test', 'user_id' => $this->owner->id]);
        $this->postJson($url, $report, $this->signedFormContext('other.test', $ip))->assertForbidden();
        $this->postJson($url, ['outcome' => 'forged'] + $report, $context)->assertUnprocessable();
        $this->postJson($url, ['outcome' => 'unconfirmed'] + $report, $context)->assertOk();
        $list()->assertJsonPath('items.0.goal_status', 'unconfirmed');
        $this->postJson($url, $report, $context)->assertOk();
        $this->postJson($url, ['outcome' => 'paused'] + $report, $context)->assertOk();
        $list()->assertJsonPath('items.0.goal_status', 'sent')->assertJsonPath('items.0.goal_counter', '123');
        $this->assertDatabaseCount('service_requests', 1);
        $body['submission_key'] = (string) Str::uuid();
        $this->postJson('/api/notify/service-request', $body, $context)->assertSuccessful()
            ->assertJsonPath('goal_eligible', false)->assertJsonPath('goal_receipt', null);
        $list()->assertJsonFragment(['goal_status' => 'duplicate']);
    }

    public function test_only_the_active_site_owner_has_access(): void
    {
        $this->postJson($this->url, $this->payload)->assertUnauthorized();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'test']);
        $this->actingAs($other, 'api')->postJson($this->url, $this->payload)->assertForbidden();
        $this->actingAs($this->owner, 'api');
        $this->postJson($this->url, ['start' => '2024-03-01'] + $this->payload)->assertUnprocessable();
        DB::table('licenses')->update(['is_active' => false]);
        $this->postJson($this->url, $this->payload)->assertForbidden();
        DB::table('licenses')->update(['is_active' => true, 'deleted_at' => now()]);
        $this->postJson($this->url, $this->payload)->assertForbidden();
    }
}
