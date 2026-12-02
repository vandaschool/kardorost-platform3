<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\OrganizationEnrollment;
use App\Services\OrganizationMembership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SubmissionFileCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    private User $student;

    private Course $course;

    private Enrollment $enrollment;

    private Assignment $assignment;

    private Submission $submission;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current private file actor and parent lock races require PostgreSQL.');
        }
        Storage::fake('learning');
        $this->organization = Organization::factory()->create();
        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->course = Course::factory()->create(['coach_id' => $this->actor->id]);
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $cohort->id, 'max_score' => 20]);
        Storage::disk('learning')->put('software-file126.pdf', '%PDF-1.4 SOFTWARE-ONLY-PRIVATE-FILE-126');
        $this->submission = Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'file_path' => 'software-file126.pdf', 'body' => 'SOFTWARE-ONLY-RESPONSE-126']);
    }

    private function asRole(string $role): void
    {
        if ($role === 'student') {
            $this->actor = $this->student;
        } else {
            $this->actor->roles()->sync(Role::where('key', $role)->pluck('id'));
        }
        if ($role === 'org_admin') {
            $this->organization->members()->attach($this->actor->id, ['kind' => 'manager']);
            $this->organization->members()->attach($this->student->id, ['kind' => 'member']);
        }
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
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();config(['filesystems.disks.learning.root'=>$argv[4]]);\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');\Illuminate\Support\Facades\Auth::guard()->setUser($actor);$submission=\App\Models\Submission::findOrFail((int)$argv[2]);$submission->load('assignment.cohort.course','enrollment.course');$request=\Illuminate\Http\Request::create('/submissions/'.$submission->id.'/file');$request->setLaravelSession(app('session.store'));$request->session()->put('organization_id',(int)$argv[5]);app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$table=$argv[3];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$table){if(!$waiting&&str_contains($sql,'from "'.$table.'"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$response=app(\App\Http\Controllers\SubmissionController::class)->file($request,$submission,app(\App\Services\LearningAccess::class));ob_start();$response->sendContent();$bytes=ob_get_clean();echo 'FILE:'.hash('sha256',$bytes);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, (string) $this->submission->id, $waitTarget, Storage::disk('learning')->path(''), (string) $this->organization->id], base_path(), null, null, 20);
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
        $this->assertTrue($blocked, 'The private file child must actually wait on this actor or enrollment row.');
        $this->assertSame(['software-file126.pdf'], Storage::disk('learning')->allFiles(), 'Private reading must not change any private file.');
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
        $cases = [];
        foreach (['student', 'coach', 'admin', 'org_admin'] as $role) {
            foreach (['activity', 'verified', 'role'] as $change) {
                $cases[$role.'_'.$change] = [$role, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_file_rechecks_current_actor_before_preparing_bytes(string $role, string $change): void
    {
        $this->asRole($role);
        $process = $this->process('users');
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),
                'role' => $this->actor->roles()->detach(),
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
        return [['enrollment_course'], ['enrollment_cohort'], ['cohort_course'], ['assignment_cohort'], ['submission_assignment'], ['submission_enrollment'], ['owner'], ['coach']];
    }

    #[DataProvider('parentChanges')]
    public function test_waiting_file_rechecks_current_parent_ownership_and_assigned_coach(string $change): void
    {
        $this->asRole(match ($change) {
            'owner' => 'student','coach' => 'coach',default => 'admin'
        });
        $course = Course::factory()->create();
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);
        $assignment = Assignment::factory()->create(['cohort_id' => $cohort->id]);
        $enrollment = Enrollment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        $other = User::factory()->create();
        $process = $this->process('courses');
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $course->id]),
                'enrollment_cohort' => Enrollment::whereKey($this->enrollment->id)->update(['cohort_id' => $cohort->id]),
                'cohort_course' => Cohort::whereKey($this->enrollment->cohort_id)->update(['course_id' => $course->id]),
                'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $cohort->id]),
                'submission_assignment' => Submission::whereKey($this->submission->id)->update(['assignment_id' => $assignment->id]),
                'submission_enrollment' => Submission::whereKey($this->submission->id)->update(['enrollment_id' => $enrollment->id]),
                'owner' => Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $other->id]),
                'coach' => Course::whereKey($this->course->id)->update(['coach_id' => $other->id]),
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

    public static function organizationChanges(): array
    {
        return [['status'], ['manager'], ['member']];
    }

    #[DataProvider('organizationChanges')]
    public function test_waiting_file_rechecks_selected_organization_after_scope_change(string $change): void
    {
        $this->asRole('org_admin');
        $process = $this->process('organizations');
        DB::beginTransaction();
        try {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            if ($change === 'member') {
                $key = $this->organization->members()->where('users.id', $this->student->id)->firstOrFail()->pivot->membership_key;
                app(OrganizationMembership::class)->endMembership($this->actor, $this->organization, $this->student, $key, 'SOFTWARE-ONLY-MEMBERSHIP-END-126', 'remove');
            } elseif ($change === 'manager') {
                $this->organization->members()->updateExistingPivot($this->actor->id, ['kind' => 'member']);
            } else {
                Organization::whereKey($this->organization->id)->update(['status' => 'suspended']);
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

    public static function readers(): array
    {
        return [['student'], ['coach'], ['admin'], ['org_admin']];
    }

    #[DataProvider('readers')]
    public function test_authorized_waiting_reader_gets_exact_file_and_changes_no_business_data(string $role): void
    {
        $this->asRole($role);
        $process = $this->process('users');
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('FILE:'.hash('sha256', '%PDF-1.4 SOFTWARE-ONLY-PRIVATE-FILE-126'), $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_shared_cohort_guard_orders_file_reads_with_real_organization_enrollment_reuse(): void
    {
        $this->asRole('student');
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $this->organization->members()->attach($manager->id, ['kind' => 'manager']);
        $this->organization->members()->attach($this->student->id, ['kind' => 'member']);
        $cohort = $this->enrollment->cohort;
        $cohort->update(['registration_open' => true, 'capacity' => 10]);
        $this->course->update(['is_published' => true]);
        $license = OrganizationLicense::factory()->create(['organization_id' => $this->organization->id, 'cohort_id' => $cohort->id, 'created_by' => $manager->id]);
        $process = $this->process('cohorts');
        DB::beginTransaction();
        try {
            Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            OrganizationLicense::whereKey($license->id)->lockForUpdate()->firstOrFail();
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            User::whereIn('id', [$manager->id, $this->student->id])->orderBy('id')->lockForUpdate()->get();
            $this->waitOnLock($process);
            $result = app(OrganizationEnrollment::class)->enroll($manager, $this->organization, $license, 1, [$this->student->id]);
            $this->assertSame(['enrolled' => 0, 'skipped' => 1], $result);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('FILE:'.hash('sha256', '%PDF-1.4 SOFTWARE-ONLY-PRIVATE-FILE-126'), $this->processOutput($process));
        $this->assertSame($before,$this->snapshot());
    }
}
