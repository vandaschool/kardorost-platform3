<?php

namespace Tests\Feature;

use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\TeachingController;
use App\Models\Assignment;
use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Consultation;
use App\Models\ConsultationSlot;
use App\Models\Course;
use App\Models\CourseCoachState;
use App\Models\Enrollment;
use App\Models\LiveSession;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\ConsultationService;
use App\Services\CourseCoachAssignments;
use App\Services\LearningAccess;
use App\Services\MediaUrl;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CoachCourseCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $coach;

    private Course $course;

    private Consultation $consultation;

    private Submission $submission;

    private LiveSession $liveSession;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current coach directory authorization and account lock ordering require PostgreSQL.');
        }
        $this->coach = User::factory()->create();
        $this->coach->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->course = Course::factory()->create(['coach_id' => $this->coach->id]);
        $student = User::factory()->create();
        $student->roles()->attach(Role::where('key', 'student')->value('id'));
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $enrollment = Enrollment::factory()->create(['user_id' => $student->id, 'course_id' => $this->course->id, 'cohort_id' => $cohort->id]);
        $assignment = Assignment::factory()->create(['cohort_id' => $cohort->id]);
        $this->liveSession = LiveSession::factory()->create(['cohort_id' => $cohort->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'is_published' => true]);
        $this->submission = Submission::factory()->create(['enrollment_id' => $enrollment->id, 'assignment_id' => $assignment->id]);
        $this->consultation = app(ConsultationService::class)->book($student, ConsultationSlot::factory()->create(['coach_id' => $this->coach->id]), 'SOFTWARE-ONLY-COACH-HOME-130');
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'notifications', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assignments', 'submissions', 'submission_reviews', 'live_sessions', 'attendances'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$request=\Illuminate\Http\Request::create('/coach','GET');$request->headers->set('X-Inertia','true');$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$result=app(\App\Http\Controllers\PanelController::class)->dashboard($request,'coach')->toResponse($request);$data=json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);echo 'OK:'.json_encode(['stats'=>$data['props']['stats'],'courses'=>$data['props']['courses'],'total'=>$data['props']['pagination']['total'],'next_consultation'=>$data['props']['next_consultation'],'next_submission_review'=>$data['props']['next_submission_review'],'next_session'=>$data['props']['next_session']],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->coach->id], base_path(), null, null, 20);
    }

    private function waitOnAccount(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput());
        preg_match('/BACKEND:(\d+)/', $process->getOutput(), $backend);
        $this->assertNotEmpty($backend);
        $blocked = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            DB::select('select pg_stat_clear_snapshot()');
            $blocked = (bool) DB::selectOne("select exists(select 1 from pg_stat_activity where pid = ? and wait_event_type = 'Lock') as waiting", [(int) $backend[1]])->waiting;
            if ($blocked) {
                break;
            }
            usleep(10000);
        }
        $this->assertTrue($blocked, 'The child must actually wait on this account row before reading counts or previews.');
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_coach_directory_rechecks_current_active_verified_coach_before_private_data(string $change): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->coach->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            match ($change) {
                'activity' => User::whereKey($this->coach->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->coach->id)->update(['phone_verified_at' => null]),
                'role' => $this->coach->roles()->sync(Role::where('key', 'student')->pluck('id')),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_coach_directory_reads_committed_reassignment_without_restoring_the_previous_choice(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('key', 'coach')->value('id'));
        $service = app(CourseCoachAssignments::class);
        $source = $service->editor($this->course);
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->coach->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $this->assertTrue($service->assign($admin, $this->course, $source['revision'], $source['fingerprint'], $other->id, true));
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertSame($this->consultation->id, $data['next_consultation']['id']);
        $this->assertCount(7, $data['next_consultation']);
        $this->assertNull($data['next_submission_review']);
        $this->assertNull($data['next_session']);
        unset($data['next_consultation'], $data['next_submission_review'], $data['next_session']);
        $this->assertSame(['stats' => ['courses' => 0], 'courses' => [], 'total' => 0], $data);
        $this->assertSame($other->id, $this->course->fresh()->coach_id);
        $this->assertSame(1, CourseCoachState::sole()->revision);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_coach_home_hides_real_cancelled_booking_and_preserves_course_directory(): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereIn('id', [$this->coach->id, $this->consultation->student_id])->orderBy('id')->lockForUpdate()->get();
            ConsultationSlot::whereKey($this->consultation->consultation_slot_id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            app(ConsultationService::class)->change($this->coach, $this->consultation, 1, 'cancel', 'SOFTWARE-ONLY-COACH-CANCELLATION-130', null);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertSame($this->submission->id, $data['next_submission_review']['id']);
        $this->assertCount(8, $data['next_submission_review']);
        $this->assertSame($this->liveSession->id, $data['next_session']['id']);
        $this->assertCount(9, $data['next_session']);
        $this->assertNull($data['next_consultation']);
        $this->assertSame(1, $data['stats']['courses']);
        $this->assertSame($this->course->id, $data['courses'][0]['id']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_coach_home_hides_a_real_reviewed_submission_without_repeating_the_review(): void
    {
        $process = $this->process();
        $submission = $this->submission;
        $enrollment = $submission->enrollment;
        $assignment = $submission->assignment;
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->sharedLock()->firstOrFail();
            Cohort::whereKey($assignment->cohort_id)->sharedLock()->firstOrFail();
            Enrollment::whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            Assignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            Submission::whereKey($submission->id)->lockForUpdate()->firstOrFail();
            User::whereKey($this->coach->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $request = Request::create('/submissions/'.$submission->id.'/review', 'PATCH', ['status' => 'reviewed', 'score' => 0, 'feedback' => 'SOFTWARE-ONLY-REVIEW136', 'expected_review_version' => 0]);
            $request->setUserResolver(fn () => $this->coach);
            $request->setLaravelSession(app('session.store'));
            app(SubmissionController::class)->review($request, $submission, app(LearningAccess::class));
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertSame($this->liveSession->id, $data['next_session']['id']);
        $this->assertNull($data['next_submission_review']);
        $this->assertSame($this->consultation->id, $data['next_consultation']['id']);
        $this->assertSame(0, $submission->fresh()->score);
        $this->assertSame('reviewed', $submission->fresh()->status);
        $this->assertSame(1, $submission->fresh()->review_version);
        $this->assertDatabaseCount('submission_reviews', 1);
        $this->assertSame(1, AuditEvent::where('action', 'assignment.reviewed')->count());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_coach_home_hides_a_real_unpublished_class_without_touching_other_actions_or_attendance(): void
    {
        $process = $this->process();
        $session = $this->liveSession;
        $cohort = $session->cohort;
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->sharedLock()->firstOrFail();
            Cohort::whereKey($cohort->id)->sharedLock()->firstOrFail();
            LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            User::whereKey($this->coach->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $request = Request::create('/teaching/'.$this->course->id.'/cohorts/'.$cohort->id.'/sessions/'.$session->id, 'PATCH', ['title' => $session->title, 'provider' => 'meet', 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'starts_at' => $session->starts_at->toIso8601String(), 'ends_at' => $session->ends_at->toIso8601String(), 'is_published' => false, 'recording_kind' => 'none', 'recording_url' => null]);
            $request->setUserResolver(fn () => $this->coach);
            $request->setLaravelSession(app('session.store'));
            app(TeachingController::class)->session($request, $this->course, $cohort, app(LearningAccess::class), app(MediaUrl::class), $session);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertNull($data['next_session']);
        $this->assertSame($this->submission->id, $data['next_submission_review']['id']);
        $this->assertSame($this->consultation->id, $data['next_consultation']['id']);
        $this->assertFalse($session->fresh()->is_published);
        $this->assertDatabaseCount('attendances', 0);
        $this->assertSame($before, $this->snapshot());
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseCoachState::query()->delete();
        }
        parent::tearDown();
    }
}
