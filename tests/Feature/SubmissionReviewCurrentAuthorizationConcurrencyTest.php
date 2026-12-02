<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\OrganizationEnrollment;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SubmissionReviewCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    private User $student;

    private Course $course;

    private Enrollment $enrollment;

    private Assignment $assignment;

    private Submission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current review actor and parent lock races require PostgreSQL.');
        }
        Storage::fake('learning');
        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->course = Course::factory()->create(['coach_id' => $this->actor->id]);
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $cohort->id, 'max_score' => 20]);
        Storage::disk('learning')->put('software-review125.pdf', '%PDF-1.4 SOFTWARE-ONLY-REVIEW-125');
        $this->submission = Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'file_path' => 'software-review125.pdf', 'body' => 'SOFTWARE-ONLY-RESPONSE-125']);
    }

    private function asAdmin(): void
    {
        $this->actor->roles()->sync(Role::where('key', 'admin')->pluck('id'));
        $coach = User::factory()->create();
        $coach->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->course->update(['coach_id' => $coach->id]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'payments', 'installments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'organizations', 'organization_user', 'lesson_progress', 'learning_reward_events', 'notifications', 'audit_events'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $files = [];
        foreach (Storage::disk('learning')->allFiles() as $file) {
            $files[$file] = hash('sha256', Storage::disk('learning')->get($file));
        }
        ksort($files);
        $out['private_files'] = $files;

        return $out;
    }

    private function process(string $waitTarget): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();config(['filesystems.disks.learning.root'=>$argv[4]]);\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');\Illuminate\Support\Facades\Auth::guard()->setUser($actor);$submission=\App\Models\Submission::findOrFail((int)$argv[2]);$submission->load('assignment.cohort.course','enrollment');$request=\Illuminate\Http\Request::create('/submissions/'.$submission->id.'/review','PATCH',['status'=>'reviewed','score'=>0,'feedback'=>'SOFTWARE-ONLY-FEEDBACK-125','expected_review_version'=>0]);$request->setLaravelSession(app('session.store'));app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$table=$argv[3];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$table){if(!$waiting&&str_contains($sql,'from "'.$table.'"')&&(str_contains($sql,'for share')||str_contains($sql,'for update'))){$waiting=true;echo "WAIT\n";flush();}});try{app(\App\Http\Controllers\SubmissionController::class)->review($request,$submission,app(\App\Services\LearningAccess::class));echo 'OK';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, (string) $this->submission->id, $waitTarget, Storage::disk('learning')->path('')], base_path(), null, null, 20);
    }

    private function waitOnLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput().$process->getOutput());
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
        $this->assertTrue($blocked, 'The review child must actually wait on this actor or enrollment row.');
        $this->assertSame(['software-review125.pdf'], Storage::disk('learning')->allFiles(), 'Review authorization must not change any private file.');
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function authorityChanges(): array
    {
        return [['coach', 'activity'], ['coach', 'verified'], ['coach', 'role'], ['admin', 'activity'], ['admin', 'verified'], ['admin', 'role']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_review_rechecks_current_staff_before_history_notification_or_audit(string $role, string $change): void
    {
        if ($role === 'admin') {
            $this->asAdmin();
        }
        $process = $this->process('users');
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),
                'role' => $this->actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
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

    public static function parentChanges(): array
    {
        return [['status'], ['enrollment_course'], ['cohort_course'], ['assignment_cohort'], ['submission_assignment'], ['submission_enrollment'], ['coach']];
    }

    #[DataProvider('parentChanges')]
    public function test_waiting_review_rechecks_current_course_and_complete_parent_chain(string $change): void
    {
        if ($change !== 'coach') {
            $this->asAdmin();
        }
        $otherCourse = Course::factory()->create();
        $otherCohort = Cohort::factory()->create(['course_id' => $otherCourse->id]);
        $otherAssignment = Assignment::factory()->create(['cohort_id' => $otherCohort->id]);
        $otherEnrollment = Enrollment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        $coach = User::factory()->create();
        $coach->roles()->attach(Role::where('key', 'coach')->value('id'));
        $process = $this->process('courses');
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'status' => Enrollment::whereKey($this->enrollment->id)->update(['status' => 'cancelled']),
                'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $otherCourse->id]),
                'cohort_course' => Cohort::whereKey($this->enrollment->cohort_id)->update(['course_id' => $otherCourse->id]),
                'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $otherCohort->id]),
                'submission_assignment' => Submission::whereKey($this->submission->id)->update(['assignment_id' => $otherAssignment->id]),
                'submission_enrollment' => Submission::whereKey($this->submission->id)->update(['enrollment_id' => $otherEnrollment->id]),
                'coach' => Course::whereKey($this->course->id)->update(['coach_id' => $coach->id]),
            };
            if ($change === 'submission_enrollment') {
                Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'version' => 1]);
            }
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

    public function test_waiting_review_after_real_organization_enrollment_reuse_writes_one_zero_grade(): void
    {
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $organization = Organization::factory()->create(['status' => 'active']);
        $organization->members()->attach($manager->id, ['kind' => 'manager']);
        $organization->members()->attach($this->student->id, ['kind' => 'member']);
        $cohort = $this->enrollment->cohort;
        $cohort->update(['registration_open' => true, 'capacity' => 10]);
        $this->course->update(['is_published' => true]);
        $license = OrganizationLicense::factory()->create(['organization_id' => $organization->id, 'cohort_id' => $cohort->id, 'created_by' => $manager->id]);
        $process = $this->process('cohorts');
        DB::beginTransaction();
        try {
            Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            OrganizationLicense::whereKey($license->id)->lockForUpdate()->firstOrFail();
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            User::whereIn('id', [$manager->id, $this->student->id])->orderBy('id')->lockForUpdate()->get();
            $this->waitOnLock($process);
            $result = app(OrganizationEnrollment::class)->enroll($manager, $organization, $license, 1, [$this->student->id]);
            $this->assertSame(['enrolled' => 0, 'skipped' => 1], $result);
            $before = $this->snapshot();
            $old = $this->submission->fresh()->getAttributes();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK', $this->processOutput($process));
        $reviewed = $this->submission->fresh();
        $this->assertSame('reviewed', $reviewed->status);
        $this->assertSame(0, $reviewed->score);
        $this->assertSame(1, $reviewed->review_version);
        $this->assertSame($old['body'], $reviewed->body);
        $this->assertSame($old['file_path'], $reviewed->file_path);
        $this->assertSame($this->actor->id, $reviewed->reviewed_by);
        $this->assertDatabaseCount('submission_reviews', 1);
        $this->assertSame(1, $this->student->notifications()->count());
        $this->assertSame(1, AuditEvent::where('action', 'assignment.reviewed')->count());
        $after = $this->snapshot();
        unset($before['submissions'], $before['submission_reviews'], $before['notifications'], $before['audit_events'], $after['submissions'], $after['submission_reviews'], $after['notifications'], $after['audit_events']);
        $this->assertSame($before, $after);
    }
}
