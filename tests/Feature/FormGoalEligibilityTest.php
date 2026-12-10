<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\FormTestCase;

class FormGoalEligibilityTest extends FormTestCase
{
    private const DOMAIN = 'tenant.example';

    private const IP = '192.0.2.42';

    protected function setUp(): void
    {
        parent::setUp();
        $owner = DB::table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'unused']);
        DB::table('licenses')->insert(['id' => 'site', 'domain' => self::DOMAIN, 'user_id' => $owner]);
        $this->withHeaders($this->signedFormContext(self::DOMAIN, self::IP));
        Mail::shouldReceive('send')->never();
    }

    private function intake(string $formId, array $payload, array $signals, bool $eligible, ?string $ticketForm = null): void
    {
        $evidence = $this->formGoalEvidence($ticketForm ?? $formId, self::DOMAIN, self::IP, $signals);
        $id = $this->postJson('/api/notify/service-request', $payload + $evidence + [
            'form_id' => $formId, 'submission_key' => (string) Str::uuid(),
        ])->assertAccepted()->assertJsonPath('goal_eligible', $eligible)->json('id');
        $this->assertDatabaseHas('service_requests', ['id' => $id, 'license_id' => 'site', 'mail_status' => 'pending']);
        $details = json_decode(DB::table('service_requests')->where('id', $id)->value('details'), true);
        $this->assertSame($eligible, $details['_goal_eligible']);
        $this->assertArrayNotHasKey('human_signals', $details);
        $this->assertArrayNotHasKey('form_ticket', $details);
    }

    public function test_email_subscription_deduplicates_and_requires_a_ticket_for_the_same_form(): void
    {
        $subscribe = ['service_type' => 'subscription', 'email' => 'Guest@Example.test'];
        $this->intake('promo1-footer-subscription', $subscribe, ['email' => true], true);
        $this->intake('promo1-footer-subscription', array_replace($subscribe, ['email' => 'guest@example.test']), ['email' => true], false);
        $subscribe['email'] = 'another@example.test';
        $this->intake('promo1-footer-subscription', $subscribe, ['phone' => true], false);
        $subscribe['email'] = 'third@example.test';
        $this->intake('promo1-footer-subscription', $subscribe, ['email' => true], false, 'promo2-contact');
    }

    public function test_warranty_uses_contract_and_preserves_every_submission(): void
    {
        $warranty = ['service_type' => 'warranty', 'name' => 'Guest', 'contract_number' => 'C-42'];
        $this->intake('promo1-warranty', $warranty, ['application' => true, 'submit_device' => 'pen'], true);
        $this->intake('promo1-warranty', $warranty, ['application' => true], false);
        $this->intake('promo1-warranty', array_replace($warranty, ['contract_number' => 'C-43']), ['email' => true], false);
        $this->assertDatabaseCount('service_requests', 3);
    }

    public function test_phone_deduplication_crosses_form_ids_and_accepts_touch_without_mouse_motion(): void
    {
        $this->intake('promo2-contact', [
            'service_type' => 'contact', 'phone' => '8 (916) 123-45-67', 'name' => 'Guest',
        ], ['phone' => true, 'submit_device' => 'touch'], true);
        $this->intake('promo2-modal-consultation', [
            'service_type' => 'consultation', 'phone' => '+79161234567', 'name' => 'Guest', 'consent' => '1',
        ], ['phone' => true, 'consent_trusted' => true], false);
        $this->intake('promo2-modal-consultation', [
            'service_type' => 'consultation', 'phone' => '+79161234568', 'name' => 'Guest', 'consent' => '1',
        ], ['phone' => true, 'consent_trusted' => false], false);
    }
}
