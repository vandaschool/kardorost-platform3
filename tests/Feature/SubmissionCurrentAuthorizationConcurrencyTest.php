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

class SubmissionCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $student;

    private Enrollment $enrollment;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current submission actor and parent lock races require PostgreSQL.');
        }
        Storage::fake('learning');
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        Storage::disk('learning')->put('software-old124.pdf', '%PDF-1.4 SOFTWARE-ONLY-ORIGINAL-124');
        Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'version' => 1, 'status' => 'revision_requested', 'body' => 'SOFTWARE-ONLY-OLD-124', 'file_path' => 'software-old124.pdf']);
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
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();config(['filesystems.disks.learning.root'=>$argv[5]]);\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');\Illuminate\Support\Facades\Auth::guard()->setUser($actor);$enrollment=\App\Models\Enrollment::findOrFail((int)$argv[2]);$assignment=\App\Models\Assignment::findOrFail((int)$argv[3]);$upload=\Illuminate\Http\UploadedFile::fake()->create('software-answer124.pdf',20,'application/pdf');$request=\Illuminate\Http\Request::create('/learning/'.$enrollment->id.'/assignments/'.$assignment->id.'/submit','POST',['body'=>'SOFTWARE-ONLY-CURRENT-124','expected_version'=>1],[],['file'=>$upload]);$request->setLaravelSession(app('session.store'));app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$table=$argv[4];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$table){if(!$waiting&&str_contains($sql,'from "'.$table.'"')&&(str_contains($sql,'for share')||str_contains($sql,'for update'))){$waiting=true;echo "WAIT\n";flush();}});try{app(\App\Http\Controllers\SubmissionController::class)->store($request,$enrollment,$assignment,app(\App\Services\LearningAccess::class));echo 'OK';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->student->id, (string) $this->enrollment->id, (string) $this->assignment->id, $waitTarget, Storage::disk('learning')->path('')], base_path(), null, null, 20);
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
        $this->assertTrue($blocked, 'The submission child must actually wait on this actor or enrollment row.');
        $this->assertSame(['software-old124.pdf'], Storage::disk('learning')->allFiles(), 'No new upload may be stored before current authorization.');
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
        return [['activity'], ['verified'], ['role']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_upload_rechecks_current_student_before_response_file_or_audit(string $change): void
    {
        $process = $this->process('users');
        DB::beginTransaction();
        try {
            User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'activity' => User::whereKey($this->student->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->student->id)->update(['phone_verified_at' => null]),
                'role' => $this->student->roles()->sync(Role::where('key', 'coach')->pluck('id')),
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
        return [['owner'], ['status'], ['assignment_cohort'], ['enrollment_course']];
    }

    #[DataProvider('parentChanges')]
    public function test_waiting_upload_rechecks_fresh_enrollment_and_assignment_binding(string $change): void
    {
        $other = User::factory()->create();
        $cohort = Cohort::factory()->create();
        $course = Course::factory()->create();
        $process = $this->process('enrollments');
        DB::beginTransaction();
        try {
            Enrollment::whereKey($this->enrollment->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'owner' => Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $other->id]),
                'status' => Enrollment::whereKey($this->enrollment->id)->update(['status' => 'cancelled']),
                'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $cohort->id]),
                'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $course->id]),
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

    public function test_authorized_waiting_upload_creates_one_next_version_and_preserves_the_previous_private_file(): void
    {
        $process = $this->process('users');
        $before = $this->snapshot();
        $old = Submission::sole()->getAttributes();
        DB::beginTransaction();
        try {
            User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK', $this->processOutput($process));
        $this->assertSame($old, Submission::where('version', 1)->sole()->getAttributes());
        $latest = Submission::where('version', 2)->sole();
        $this->assertSame('submitted', $latest->status);
        $this->assertSame('SOFTWARE-ONLY-CURRENT-124', $latest->body);
        Storage::disk('learning')->assertExists($latest->file_path);
        $this->assertSame(1, AuditEvent::where('action', 'assignment.submitted')->count());
        $after = $this->snapshot();
        $this->assertSame($before['private_files']['software-old124.pdf'], $after['private_files']['software-old124.pdf']);
        unset($before['submissions'], $before['audit_events'], $before['private_files'], $after['submissions'], $after['audit_events'], $after['private_files']);
        $this->assertSame($before, $after);
    }

    public function test_shared_cohort_guard_avoids_inverse_user_enrollment_locks_with_real_organization_enrollment_reuse(): void
    {
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $organization = Organization::factory()->create(['status' => 'active']);
        $organization->members()->attach($manager->id, ['kind' => 'manager']);
        $organization->members()->attach($this->student->id, ['kind' => 'member']);
        $cohort = $this->enrollment->cohort;
        $cohort->update(['registration_open' => true, 'capacity' => 10]);
        $cohort->course->update(['is_published' => true]);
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
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK', $this->processOutput($process));
        $this->assertSame(1, Submission::where('version', 2)->count());
        $this->assertSame(1, AuditEvent::where('action', 'assignment.submitted')->count());
        $after = $this->snapshot();
        $this->assertSame($before['private_files']['software-old124.pdf'], $after['private_files']['software-old124.pdf']);
        unset($before['submissions'], $before['audit_events'], $before['private_files'], $after['submissions'], $after['audit_events'], $after['private_files']);
        $this->assertSame($before, $after);
    }
}
