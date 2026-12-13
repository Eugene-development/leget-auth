<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\FormTestCase;

class LessonFeedbackTest extends FormTestCase
{
    use RefreshDatabase;

    private const URL = '/api/university/lesson-feedback';

    private function account(Role $role): User
    {
        $user = User::create(['name' => 'Студент', 'email' => 'student@example.test', 'password' => bcrypt('secret-password')]);
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    public function test_only_students_can_send_feedback_for_a_real_lesson(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
        $user = $this->account(Role::Client);
        $this->actingAs($user, 'api')->postJson(self::URL)->assertForbidden();
        $user->forceFill(['university_enrolled_at' => now()])->save();
        $this->postJson(self::URL, ['message' => '   '])->assertJsonValidationErrors('message');
        $this->assertDatabaseCount('service_requests', 0);
    }

    public function test_feedback_goes_only_to_platform_and_survives_smtp_failure(): void
    {
        (require base_path('../leget-db/database/migrations/2026_09_23_140000_create_university_tables.php'))->up();
        (require base_path('../leget-db/database/migrations/2026_09_27_160000_extend_university_content.php'))->up();
        DB::table('university_courses')->insert([
            'slug' => 'design', 'title' => 'Дизайн', 'discipline' => 'Проектирование',
            'description' => 'Курс', 'position' => 1,
            'curriculum' => json_encode(['lessons' => [['id' => 'intro', 'title' => 'Введение']]]),
        ]);
        $student = $this->account(Role::Student);
        $this->actingAs($student, 'api');
        DB::table('licenses')->insert(['id' => (string) Str::ulid(), 'domain' => 'site.test', 'user_id' => $student->id]);
        $this->withHeaders($this->signedFormContext('site.test'));
        $payload = [
            'course_slug' => 'design', 'lesson_id' => 'intro', 'message' => 'Уточните размер',
            'submission_key' => (string) Str::uuid(), 'email' => 'fake@example.test', 'lesson_title' => 'Подмена',
        ];
        $this->postJson(self::URL, ['lesson_id' => 'unknown'] + $payload)->assertNotFound();
        $id = $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('mail_status', 'pending')->json('id');
        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('service_requests', 1);
        $this->assertDatabaseHas('service_requests', [
            'id' => $id, 'license_id' => null, 'created_by' => $student->id,
            'email' => $student->email, 'message' => $payload['message'],
        ]);
        $this->assertDatabaseCount('service_request_mail_deliveries', 1);
        $this->assertDatabaseHas('service_request_mail_deliveries', [
            'service_request_id' => $id, 'kind' => 'admin', 'recipient_email' => config('forms.recipient'),
        ]);
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->drainFormMail();
        $this->assertDatabaseHas('service_requests', ['id' => $id, 'mail_status' => 'pending', 'mail_attempts' => 1]);
        $this->travel(1)->day();
        Mail::shouldReceive('send')->once()->withArgs(function ($view, $data) {
            $this->assertSame('Дизайн (design)', $data['display_details']['Курс']);
            $this->assertSame('Введение (intro)', $data['display_details']['Урок']);

            return true;
        });
        $this->drainFormMail();
        $this->assertDatabaseHas('service_requests', ['id' => $id, 'mail_status' => 'sent']);
    }
}
