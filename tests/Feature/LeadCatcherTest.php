<?php

namespace Tests\Feature;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\FormTestCase;

class LeadCatcherTest extends FormTestCase
{
    private function payload(): array
    {
        return ['form_id' => 'promo1-lead-catcher', 'service_type' => 'consultation',
            'phone' => '+79990000000', 'consent' => '1', 'submission_key' => (string) Str::uuid(),
            'source_url' => 'https://tenant.example/catalog'];
    }

    public function test_phone_only_request_is_committed_before_mail_and_retry_is_idempotent(): void
    {
        $owner = DB::table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'unused']);
        DB::table('licenses')->insert(['id' => 'lead-site', 'domain' => 'tenant.example', 'user_id' => $owner]);
        $this->withHeaders($this->signedFormContext('tenant.example'));
        Mail::shouldReceive('send')->once()->withArgs(function ($view, $data, $callback) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('service_requests', ['id' => $data['request_id'], 'recipient_email' => 'owner@example.com']);
            $this->assertSame('Получите бесплатную консультацию', $data['form_title']);
            $this->assertSame('Получено', $data['display_details']['Согласие на обработку персональных данных']);

            return true;
        });
        $payload = $this->payload();
        $id = $this->postJson('/api/notify/service-request', $payload)->assertSuccessful()->json('id');
        $this->drainFormMail();
        $this->postJson('/api/notify/service-request', $payload)->assertSuccessful()->assertJsonPath('id', $id);
        $this->drainFormMail();
        $this->assertDatabaseHas('service_requests', ['id' => $id, 'name' => '', 'phone' => '+79990000000']);
        $this->assertDatabaseCount('service_requests', 1);
        $this->assertDatabaseCount('conversions', 1);
    }

    public function test_consent_phone_and_type_are_required_and_other_forms_still_require_name(): void
    {
        Mail::shouldReceive('send')->never();
        foreach ([['consent' => null], ['consent' => '0'], ['phone' => 'abc'], ['phone' => '+7999'], ['service_type' => 'assembly'], ['form_id' => 'service-order']] as $change) {
            $this->postJson('/api/notify/service-request', array_replace($this->payload(), $change))->assertUnprocessable();
        }
        $this->assertDatabaseCount('service_requests', 0);
    }

    public function test_promo_2_and_3_use_the_same_consultation_rules(): void
    {
        Mail::shouldReceive('send')->never();
        foreach (['promo2-lead-catcher', 'promo3-lead-catcher'] as $formId) {
            $payload = array_replace($this->payload(), ['form_id' => $formId]);
            $this->postJson('/api/notify/service-request', array_replace($payload, ['consent' => '0']))->assertUnprocessable();
            $this->postJson('/api/notify/service-request', array_replace($payload, ['service_type' => 'assembly']))->assertUnprocessable();
            $id = $this->postJson('/api/notify/service-request', $payload)->assertAccepted()->json('id');
            $this->postJson('/api/notify/service-request', $payload)->assertAccepted()->assertJsonPath('id', $id);
            $this->assertDatabaseHas('service_requests', [
                'id' => $id, 'phone' => '+79990000000', 'name' => '', 'mail_status' => 'pending',
            ]);
        }
        $this->assertDatabaseCount('service_requests', 2);
    }

    public function test_promo_2_goal_requires_valid_signals_but_always_saves_and_retries_the_request(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::shouldReceive('send')->never();
        $owner = DB::table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'unused']);
        DB::table('licenses')->insert([
            ['id' => 'lead-site', 'domain' => 'tenant.example', 'user_id' => $owner],
            ['id' => 'other-site', 'domain' => 'other.example', 'user_id' => $owner],
        ]);
        $secret = str_repeat('s', 64);
        $ip = '192.0.2.1';
        config(['forms.context_secret' => $secret, 'forms.goal_hosting_cidrs' => ['198.51.100.0/24']]);
        $sign = static function (array $data, string $purpose = '') use ($secret): string {
            $payload = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

            return $payload.'.'.hash_hmac('sha256', $purpose.$payload, $secret);
        };
        $context = fn (string $domain, string $address) =>
            ['X-Leget-Form-Context' => $sign(['domain' => $domain, 'timestamp' => time(), 'client_ip' => $address])];
        $ticket = fn (string $domain, string $address, int $age = 10) =>
            $sign(['domain' => $domain, 'ip' => $address, 'opened' => time() - $age], 'leget-promo2-lead-catcher:v1:');
        $signals = [
            'v' => 1, 'ms' => 4100, 'trusted_submit' => true, 'submit_device' => 'keyboard',
            'consent_trusted' => true, 'phone_input' => 1, 'paste' => true,
        ];
        $payload = array_replace($this->payload(), [
            'form_id' => 'promo2-lead-catcher', 'phone' => '+79161234567',
            'form_ticket' => $ticket('tenant.example', $ip), 'human_signals' => json_encode($signals),
        ]);
        $send = fn (array $data) => $this->postJson('/api/notify/service-request', $data)->assertAccepted();
        $this->withHeaders($context('tenant.example', $ip));
        $id = $send($payload)->assertJsonPath('goal_eligible', true)->json('id');
        $send(array_replace($payload, ['form_ticket' => 'expired', 'human_signals' => 'changed']))
            ->assertJsonPath('id', $id)->assertJsonPath('goal_eligible', true);
        $details = json_decode(DB::table('service_requests')->where('id', $id)->value('details'), true);
        $this->assertSame(['consent' => '1', '_goal_eligible' => true], $details);
        $send(array_replace($payload, ['submission_key' => (string) Str::uuid()]))->assertJsonPath('goal_eligible', false);

        foreach ([
            ['form_ticket' => $ticket('tenant.example', $ip, 2)],
            ['form_ticket' => $ticket('tenant.example', '192.0.2.2')],
            ['form_ticket' => $ticket('tenant.example', $ip, 1801)],
            ['form_ticket' => null],
            ['company_fax' => 'filled'],
            ['human_signals' => ['unexpected']],
            ['human_signals' => json_encode(array_replace($signals, ['trusted_submit' => false]))],
            ['human_signals' => json_encode(array_replace($signals, ['submit_device' => 'unknown']))],
            ['human_signals' => json_encode(array_replace($signals, ['submit_device' => 'mouse', 'mouse_moved' => true, 'off_center' => false]))],
            ['phone' => '+74951234567'],
        ] as $index => $change) {
            $attempt = array_replace($payload, ['submission_key' => (string) Str::uuid(), 'phone' => '+7916123458'.$index], $change);
            $rejectedGoal = $send($attempt)->assertJsonPath('goal_eligible', false)->json('id');
            $this->assertDatabaseHas('service_requests', ['id' => $rejectedGoal, 'mail_status' => 'pending']);
        }

        $this->withHeaders($context('tenant.example', '198.51.100.2'));
        $send(array_replace($payload, [
            'submission_key' => (string) Str::uuid(), 'phone' => '+79162223344',
            'form_ticket' => $ticket('tenant.example', '198.51.100.2'),
        ]))->assertJsonPath('goal_eligible', false);

        $this->withHeaders($context('other.example', $ip));
        $send(array_replace($payload, [
            'submission_key' => (string) Str::uuid(), 'form_ticket' => $ticket('other.example', $ip),
            'human_signals' => json_encode(array_replace($signals, [
                'submit_device' => 'touch', 'phone_input' => 10, 'paste' => false, 'touch_input' => true,
            ])),
        ]))->assertJsonPath('goal_eligible', true);

        $this->travel(25)->hours();
        $this->withHeaders($context('tenant.example', $ip));
        $send(array_replace($payload, [
            'submission_key' => (string) Str::uuid(),
            'human_signals' => json_encode(array_replace($signals, [
                'submit_device' => 'mouse', 'typed' => true, 'paste' => false,
                'mouse_moved' => true, 'off_center' => true,
            ])),
        ]))->assertJsonPath('goal_eligible', true);
        $this->assertDatabaseCount('service_requests', 15);
    }

    public function test_smtp_failure_is_accepted_and_retried_without_duplicate(): void
    {
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $payload = $this->payload();
        $id = $this->postJson('/api/notify/service-request', $payload)->assertStatus(202)->assertJsonPath('mail_status', 'pending')->json('id');
        $this->drainFormMail();
        $this->postJson('/api/notify/service-request', $payload)->assertStatus(202)->assertJsonPath('id', $id);
        $this->drainFormMail();
        Mail::shouldReceive('send')->once();
        $this->travel(3)->minutes();
        $this->artisan('forms:retry-mail')->assertSuccessful();
        $this->assertDatabaseHas('service_requests', ['id' => $id, 'mail_status' => 'sent']);
        $this->assertDatabaseCount('service_requests', 1);
    }

    public function test_database_failure_never_sends_mail(): void
    {
        Mail::shouldReceive('send')->never();
        Schema::drop('conversions');
        $this->postJson('/api/notify/service-request', $this->payload())->assertStatus(500);
        $this->assertDatabaseCount('service_requests', 0);
    }
}
