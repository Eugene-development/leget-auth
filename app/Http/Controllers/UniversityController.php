<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FormSubmissionService;
use App\Services\LoginSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UniversityController extends Controller
{
    /** Public proof by certificate UUID; private student records remain protected. */
    public function verifyCertificate(Request $request)
    {
        $input = $request->validate([
            'certificate_id' => 'required|string|uuid',
        ], [
            'certificate_id.required' => 'Введите ID записи сертификата.',
            'certificate_id.string' => 'Введите ID записи сертификата.',
            'certificate_id.uuid' => 'Проверьте ID: он должен совпадать с номером записи в сертификате.',
        ]);
        $id = strtolower(trim($input['certificate_id']));
        $certificate = DB::table('university_certificates')->where('id', $id)->first();
        if (! $certificate) {
            return response()->json(['message' => 'Сертификат с таким ID не найден. Проверьте номер записи.'], 404)
                ->header('Cache-Control', 'private, no-store');
        }

        // Match the account, never the display name: different students can share a name.
        // Read issued snapshots, so archived/revised courses still verify correctly.
        $now = now();
        $certificates = DB::table('university_certificates')->where('user_id', $certificate->user_id)
            ->orderByDesc('issued_at')->orderBy('id')
            ->get(['id', 'course_title', 'discipline', 'issued_at'])
            ->map(fn ($record) => $this->presentCertificate($record, $now));

        return response()->json([
            'designer_name' => $certificate->student_name,
            'matched_certificate_id' => $certificate->id,
            'certificates' => $certificates,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function catalog()
    {
        return response()->json(['courses' => DB::table('university_courses')->where('status', 'published')->orderBy('position')->get()
            ->map(fn ($course) => $this->present($course, false))]);
    }

    public function enroll(Request $request, LoginSession $sessions)
    {
        // Any authenticated role may add education without replacing its existing role.
        $user = DB::transaction(function () use ($request) {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $user->forceFill(['university_enrolled_at' => $user->university_enrolled_at ?? now()])->save();

            return $user;
        });

        return response()->json(['success' => true, ...$sessions->reissue($user, $request->bearerToken())]);
    }

    public function course(string $slug)
    {
        return response()->json(['course' => $this->present($this->find($slug), true)]);
    }

    public function dashboard(Request $request)
    {
        $id = $request->user()->id;
        $now = now();
        $certificates = DB::table('university_certificates')->where('user_id', $id)->orderByDesc('issued_at')->get();
        $renewalStarts = [];
        foreach ($certificates as $certificate) {
            $expiry = $this->certificateExpiry($certificate);
            if ($expiry->lte($now)) {
                $renewalStarts[$certificate->course_slug] ??= $expiry->toDateTimeString();
            }
        }

        return response()->json([
            'student' => ['name' => $request->user()->name, 'email' => $request->user()->email],
            'courses' => DB::table('university_courses')->where(fn ($q) => $q->where('status', 'published')->orWhere(fn ($q) => $q->where('status', 'archived')->whereIn('slug', DB::table('university_attempts')->where('user_id', $id)->select('course_slug'))))->orderBy('position')->get()->map(fn ($c) => $this->present($c, false)),
            'attempts' => DB::table('university_attempts')->where('user_id', $id)
                ->orderByDesc('id')->get(['id', 'course_slug', 'assessment', 'score', 'passed', 'created_at'])
                ->map(fn ($attempt) => (array) $attempt + [
                    'grade' => $this->grade((int) $attempt->score),
                    'counts_toward_progress' => $attempt->created_at >= ($renewalStarts[$attempt->course_slug] ?? ''),
                ]),
            'certificates' => $certificates->map(fn ($certificate) => $this->presentCertificate($certificate, $now)),
        ]);
    }

    public function feedback(Request $request, FormSubmissionService $forms)
    {
        $input = $request->validate([
            'course_slug' => 'required|string|max:160',
            'lesson_id' => 'required|string|max:80',
            'message' => 'required|string|max:3000',
            'submission_key' => 'required|uuid',
        ]);
        $course = $this->find($input['course_slug']);
        $curriculum = json_decode($course->curriculum, true, 512, JSON_THROW_ON_ERROR);
        $lesson = collect($curriculum['lessons'])->firstWhere('id', '===', $input['lesson_id']);
        abort_unless($lesson, 404);

        // University feedback belongs to the platform even on a licensed host.
        $request->attributes->set('crm_site', null);
        $request->attributes->set('crm_actor', $request->user()->id);
        $row = $forms->accept([
            'service_type' => 'lesson-feedback', 'form_id' => 'university-lesson-feedback',
            'form_title' => 'Замечание или предложение по уроку',
            'submission_key' => $input['submission_key'], 'message' => $input['message'],
            'name' => $request->user()->name, 'email' => $request->user()->email,
            'course_slug' => $course->slug, 'course_title' => $course->title,
            'lesson_id' => $lesson['id'], 'lesson_title' => $lesson['title'],
        ], $request);

        return response()->json([
            'success' => true, 'id' => $row->id, 'status' => $row->status,
            'mail_status' => $row->mail_status, 'message' => 'Спасибо! Ваше сообщение принято.',
        ]);
    }

    public function assess(Request $request, string $slug)
    {
        return DB::transaction(function () use ($request, $slug) {
            $course = $this->find($slug, true);
            $curriculum = json_decode($course->curriculum, true, 512, JSON_THROW_ON_ERROR);
            $input = $request->validate([
                'assessment' => 'required|string|max:80', 'request_key' => 'required|uuid',
                'answers' => 'required|array|min:1|max:50', 'answers.*' => 'required|integer|min:0|max:10',
            ]);
            $isExam = $input['assessment'] === 'exam';
            $lesson = collect($curriculum['lessons'])->firstWhere('id', $input['assessment']);
            abort_unless($isExam || $lesson, 404);
            $questions = $isExam ? $curriculum['exam'] : $lesson['questions'];
            $answers = array_map(static fn ($answer) => (int) $answer, $input['answers']);
            ksort($answers);
            abort_unless(count($answers) === count($questions), 422, 'Ответьте на все вопросы.');
            foreach ($questions as $question) {
                abort_unless(array_key_exists($question['id'], $answers) && isset($question['options'][$answers[$question['id']]]), 422, 'Некорректный вариант ответа.');
            }
            $hash = hash('sha256', json_encode([$slug, $input['assessment'], $answers]));
            $result = DB::transaction(function () use ($request, $input, $slug, $course, $curriculum, $questions, $answers, $hash, $isExam) {
                // Serializes attempts/certificate issuance for the same student.
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                abort_unless($user->hasAbility('university.study'), 403);
                $old = DB::table('university_attempts')->where('user_id', $user->id)->where('request_key', $input['request_key'])->first();
                if ($old) {
                    abort_unless(hash_equals($old->payload_hash, $hash), 409, 'Этот ключ уже использован для другого ответа.');

                    return $this->result($old, $questions, $answers);
                }
                $now = now()->startOfSecond();
                $certificate = null;
                $renewalNumber = 0;
                if ($isExam) {
                    $certificate = DB::table('university_certificates')->where('user_id', $user->id)
                        ->where('course_slug', $slug)->orderByDesc('renewal_number')->first();
                    $lessonPasses = DB::table('university_attempts')->where('user_id', $user->id)
                        ->where('course_slug', $slug)->where('passed', true);
                    if ($certificate && ($expiry = $this->certificateExpiry($certificate))->lte($now)) {
                        $lessonPasses->where('created_at', '>=', $expiry);
                        $renewalNumber = $certificate->renewal_number + 1;
                        $certificate = null;
                    }
                    $passed = $lessonPasses->pluck('assessment')->all();
                    foreach ($curriculum['lessons'] as $lesson) {
                        abort_unless(in_array($lesson['id'], $passed, true), 422, 'Сначала сдайте тесты всех статей курса.');
                    }
                }
                $correct = count(array_filter($questions, fn ($q) => $answers[$q['id']] === $q['correct']));
                $score = (int) round($correct / count($questions) * 100);
                $passed = $score >= ($isExam ? 75 : 50);
                $id = DB::table('university_attempts')->insertGetId([
                    'user_id' => $user->id, 'course_slug' => $slug, 'assessment' => $input['assessment'],
                    'request_key' => $input['request_key'], 'payload_hash' => $hash,
                    'answers' => json_encode($answers), 'score' => $score, 'passed' => $passed, 'created_at' => $now,
                ]);
                if ($isExam && $passed && ! $certificate) {
                    DB::table('university_certificates')->insert([
                        'id' => (string) Str::uuid(), 'user_id' => $user->id, 'course_slug' => $slug,
                        'student_name' => $user->name, 'course_title' => $course->title, 'discipline' => $course->discipline,
                        'score' => $score, 'issued_at' => $now, 'renewal_number' => $renewalNumber,
                    ]);
                }

                return $this->result(DB::table('university_attempts')->find($id), $questions, $answers);
            });

            return response()->json($result);
        });
    }

    public function certificate(Request $request, string $id)
    {
        $certificate = DB::table('university_certificates')->where('id', $id)->where('user_id', $request->user()->id)->first();
        abort_unless($certificate, 404);

        return response()->json(['certificate' => $this->presentCertificate($certificate, now())]);
    }

    public function interviews(?string $slug = null)
    {
        $query = DB::table('university_interviews')->where('status', 'published');
        if ($slug) {
            $row = $query->where('slug', $slug)->first();
            abort_unless($row, 404);
            $row->chapters = json_decode($row->chapters, true);
            $row->transcript = json_decode($row->transcript, true);

            return response()->json(['interview' => $row]);
        }

        return response()->json(['interviews' => $query->orderBy('position')->get(['slug', 'title', 'speaker', 'description', 'cover_id', 'video_id'])]);
    }

    public function resources()
    {
        return response()->json(['resources' => DB::table('university_resources')->where('status', 'published')->orderBy('position')->get()]);
    }

    private function find(string $slug, bool $lock = false): object
    {
        $query = DB::table('university_courses')->where('slug', $slug)->whereIn('status', ['published', 'archived']);
        if ($lock) {
            $query->lockForUpdate();
        }
        $course = $query->first();
        abort_unless($course, 404);

        return $course;
    }

    private function present(object $course, bool $learning): array
    {
        $curriculum = json_decode($course->curriculum, true, 512, JSON_THROW_ON_ERROR);
        $clean = fn ($q) => ['id' => $q['id'], 'text' => $q['text'], 'options' => $q['options']];

        return [
            'slug' => $course->slug, 'discipline' => $course->discipline, 'title' => $course->title,
            'description' => $course->description, 'status' => $course->status,
            'cover_id' => $learning ? $course->cover_id : null,
            'lessons' => array_map(fn ($l) => ['id' => $l['id'], 'title' => $l['title']] + ($learning ? [
                'sections' => $l['sections'], 'practice' => $l['practice'] ?? null, 'video_id' => $l['video_id'] ?? null, 'questions' => array_map($clean, $l['questions']),
            ] : []), $curriculum['lessons']),
            'exam' => $learning ? array_map($clean, $curriculum['exam']) : [],
        ];
    }

    private function grade(int $score): int
    {
        return $score >= 90 ? 5 : ($score >= 75 ? 4 : ($score >= 50 ? 3 : 2));
    }

    private function result(object $attempt, array $questions, array $answers): array
    {
        $certificateId = null;
        if ($attempt->assessment === 'exam' && $attempt->passed) {
            // A retry of the original request must still reference the certificate from that exam.
            $certificates = DB::table('university_certificates')->where('user_id', $attempt->user_id)
                ->where('course_slug', $attempt->course_slug);
            $certificateId = (clone $certificates)->where('issued_at', '<=', $attempt->created_at)
                ->orderByDesc('renewal_number')->value('id')
                // Legacy issuance used a separate timestamp and could cross a second boundary.
                ?? $certificates->where('renewal_number', 0)->value('id');
        }

        return ['id' => $attempt->id, 'score' => $attempt->score, 'passed' => (bool) $attempt->passed,
            'grade' => $this->grade((int) $attempt->score),
            'certificate_id' => $certificateId,
            'feedback' => array_map(fn ($q) => ['id' => $q['id'], 'correct' => $answers[$q['id']] === $q['correct'], 'explanation' => $q['explanation']], $questions)];
    }

    private function certificateExpiry(object $certificate): Carbon
    {
        return Carbon::parse($certificate->issued_at)->addYearNoOverflow();
    }

    private function presentCertificate(object $certificate, Carbon $now): array
    {
        $expiry = $this->certificateExpiry($certificate);
        $data = (array) $certificate;
        unset($data['renewal_number']);

        return $data + ['expires_at' => $expiry->toIso8601String(), 'is_valid' => $expiry->gt($now)];
    }
}
