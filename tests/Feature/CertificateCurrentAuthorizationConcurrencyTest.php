<?php

namespace Tests\Feature;

use App\Models\CertificatePolicy;
use App\Models\CertificateRequest;
use App\Models\CertificateVisibilityEvent;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Role;
use App\Models\User;
use App\Services\Certification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CertificateCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    private Lesson $lesson;

    private ?CertificateRequest $application = null;

    private ?CourseCertificate $certificate = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual certificate account, parent, privacy and decision races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id])->fresh();
        $this->lesson = Lesson::factory()->create(['course_section_id' => CourseSection::factory()->create(['course_id' => $this->enrollment->course_id])->id]);
        LessonProgress::create(['enrollment_id' => $this->enrollment->id, 'lesson_id' => $this->lesson->id, 'completed_at' => now()]);
        app(Certification::class)->configure($this->admin, $this->enrollment->cohort, $this->settings(0));
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    private function settings(int $revision = 1): array
    {
        return ['revision' => $revision, 'enabled' => true, 'title' => 'Software-only certificate race109', 'issuer' => 'Software verification only; no official validity', 'lesson_ids' => [$this->lesson->id], 'session_ids' => [], 'assignment_ids' => [], 'attendance_percent' => 100, 'score_percent' => 70, 'require_settled' => false, 'reviewed' => true];
    }

    private function prepare(string $operation): void
    {
        if (! in_array($operation, ['configure', 'disable', 'student_new'], true)) {
            $this->application = app(Certification::class)->request($this->student, $this->enrollment, 1, $this->student->name);
        }
        if (in_array($operation, ['issue_replay', 'revoke', 'visibility'], true)) {
            $this->certificate = app(Certification::class)->review($this->admin, $this->application, 1, 'issue', 'Software-only facts reviewed109');
        }
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CertificateVisibilityEvent::query()->delete();
            CourseCertificate::query()->delete();
            CertificateRequest::query()->delete();
            CertificatePolicy::query()->delete();
        }
        parent::tearDown();
    }

    private function actor(string $operation): User
    {
        return str_starts_with($operation, 'student_') || in_array($operation, ['withdraw', 'visibility'], true) ? $this->student : $this->admin;
    }

    private function process(string $operation, string $barrier = 'courses'): Process
    {
        $ids = ['actor' => $this->actor($operation)->id, 'enrollment' => $this->enrollment->id, 'application' => $this->application?->id, 'certificate' => $this->certificate?->id];
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$ids=json_decode($argv[1],true,flags:JSON_THROW_ON_ERROR);$op=$argv[2];$actor=\App\Models\User::findOrFail($ids['actor']);$actor->load('roles');$enrollment=\App\Models\Enrollment::findOrFail($ids['enrollment']);$cohort=$enrollment->cohort;$application=$ids['application']?\App\Models\CertificateRequest::findOrFail($ids['application']):null;$certificate=$ids['certificate']?\App\Models\CourseCertificate::findOrFail($ids['certificate']):null;$seen=false;$barrier='"'.$argv[3].'"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen,$barrier){if(!$seen&&str_contains($sql,$barrier)&&str_contains($sql,'for update')){$seen=true;echo "AT_LOCK\n";flush();}});$service=app(\App\Services\Certification::class);try{if(in_array($op,['configure','disable'],true)){$data=json_decode($argv[4],true,flags:JSON_THROW_ON_ERROR);$data['enabled']=$op==='configure';$data['title']='Next software-only policy109';$service->configure($actor,$cohort,$data);echo 'SUCCESS';}elseif(str_starts_with($op,'student_')){$r=$service->request($actor,$enrollment,1,$actor->name);echo 'REQUEST:'.$r->id;}elseif(in_array($op,['issue','issue_replay'],true)){$r=$service->review($actor,$application,1,'issue','Software-only issue review109');echo 'CERT:'.$r->id;}elseif($op==='reject'){$service->review($actor,$application,1,'reject','Software-only correction109');echo 'SUCCESS';}elseif($op==='revoke'){$service->revoke($actor,$certificate,1,'Software-only revocation109');echo 'SUCCESS';}elseif($op==='withdraw'){$service->withdraw($actor,$application,1);echo 'SUCCESS';}elseif($op==='visibility'){$service->visibility($actor,$certificate,1,false,false);echo 'SUCCESS';}}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Illuminate\Database\Eloquent\ModelNotFoundException){echo 'MISSING';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, json_encode($ids, JSON_THROW_ON_ERROR), $operation, $barrier, json_encode($this->settings(), JSON_THROW_ON_ERROR)], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $p): void
    {
        $p->start();
        $this->assertTrue($p->waitUntil(fn ($type, $output) => str_contains($output, 'AT_LOCK')), $p->getErrorOutput());
    }

    private function processOutput(Process $p): string
    {
        try {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

            return substr($p->getOutput(), strpos($p->getOutput(), "AT_LOCK\n") + strlen("AT_LOCK\n"));
        } finally {
            if ($p->isRunning()) {
                $p->stop();
            }
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'role_user', 'certificate_policies', 'certificate_requests', 'course_certificates', 'certificate_visibility_events', 'audit_events', 'notifications', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'consultation_grants'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

return $result;
    }

    public static function adminCases(): array
    {
        $cases = [];
        foreach (['configure', 'disable', 'issue', 'reject', 'issue_replay', 'revoke'] as $operation) {
            foreach (['activity', 'role'] as $change) {
                foreach (['courses', 'users'] as $barrier) {
                    $cases[$operation.'_'.$change.'_'.$barrier] = [$operation, $change, $barrier];
                }
            }
        }

return $cases;
    }

    #[DataProvider('adminCases')]
    public function test_current_admin_after_wait_for_course_or_account_for_every_management_action(string $operation, string $change, string $barrier): void
    {
        $this->prepare($operation);
        $p = $this->process($operation, $barrier);
        $expected = null;
        DB::transaction(function () use ($p, $change, $barrier, &$expected): void {
            if ($barrier === 'courses') {
                Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            } else {
                User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            }$this->waitAtLock($p);
            if ($change === 'activity') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'coach')->pluck('id'));
            }$expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    public static function studentCases(): array
    {
        return [['student_new', 'activity'], ['student_new', 'role'], ['student_pending', 'activity'], ['student_pending', 'role']];
    }

    #[DataProvider('studentCases')]
    public function test_current_student_after_parent_wait_for_new_and_existing_pending_request(string $operation, string $change): void
    {
        $this->prepare($operation);
        $p = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($p, $change, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            if ($change === 'activity') {
                User::whereKey($this->student->id)->update(['is_active' => false]);
            } else {
                $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
            }$expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    public static function privacyCases(): array
    {
        return [['withdraw'], ['visibility']];
    }

    #[DataProvider('privacyCases')]
    public function test_owner_privacy_actions_recheck_current_activity_after_parent_wait(string $operation): void
    {
        $this->prepare($operation);
        $p = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            User::whereKey($this->student->id)->update(['is_active' => false]);
            $expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    #[DataProvider('privacyCases')]
    public function test_active_owner_keeps_privacy_actions_when_student_role_is_removed_during_wait(string $operation): void
    {
        $this->prepare($operation);
        $p = $this->process($operation);
        $definition = $this->certificate?->definition ?? $this->application->definition;
        $consent = $this->application->public_consent_at->toIso8601String();
        DB::transaction(function () use ($p): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        });
        $this->assertSame('SUCCESS', $this->processOutput($p));
        if ($operation === 'withdraw') {
            $this->assertSame('withdrawn', $this->application->fresh()->status);
            $this->assertSame($definition, $this->application->fresh()->definition);
        } else {
            $this->assertFalse($this->certificate->fresh()->public_enabled);
            $this->assertSame('issued', $this->certificate->fresh()->status);
            $this->assertSame($definition, $this->certificate->fresh()->definition);
        }$this->assertSame($consent, $this->application->fresh()->public_consent_at->toIso8601String());
        $this->assertSame('active', $this->enrollment->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_new_request_waiter_rechecks_the_actual_enrollment_owner(): void
    {
        $other = $this->user('student');
        $p = $this->process('student_new');
        $expected = null;
        DB::transaction(function () use ($p, $other, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $this->enrollment->update(['user_id' => $other->id]);
            $expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
        $this->assertDatabaseCount('certificate_requests', 0);
    }

    #[DataProvider('privacyCases')]
    public function test_privacy_waiter_cannot_follow_a_child_record_moved_to_another_enrollment(string $operation): void
    {
        $this->prepare($operation);
        $other = Enrollment::factory()->create(['user_id' => $this->user('student')->id]);
        $p = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($p, $other, $operation, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            if ($operation === 'withdraw') {
                CertificateRequest::whereKey($this->application->id)->update(['enrollment_id' => $other->id]);
            } else {
                CourseCertificate::whereKey($this->certificate->id)->update(['enrollment_id' => $other->id]);
            }$expected = $this->snapshot();
        });
        $this->assertSame('MISSING', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_two_final_issuance_requests_keep_one_document_and_one_issue_notification(): void
    {
        $this->prepare('issue');
        $ps = [$this->process('issue'), $this->process('issue')];
        DB::transaction(function () use ($ps): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        $this->assertSame($results[0], $results[1]);
        $this->assertStringStartsWith('CERT:', $results[0]);
        $this->assertDatabaseCount('course_certificates', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'certificate.issued')->count());
        $this->assertSame('issued', $this->application->fresh()->status);
        $this->assertSame(2, $this->application->fresh()->revision);
        $this->assertSame('active', $this->enrollment->fresh()->status);
    }

    public function test_admin_issue_waiter_does_not_issue_a_request_withdrawn_while_waiting(): void
    {
        $this->prepare('issue');
        $p = $this->process('issue');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            app(Certification::class)->withdraw($this->student, $this->application, 1);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
        $this->assertDatabaseCount('course_certificates', 0);
    }

    public function test_owner_withdrawal_waiter_does_not_overwrite_a_document_issued_while_waiting(): void
    {
        $this->prepare('withdraw');
        $p = $this->process('withdraw');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            app(Certification::class)->review($this->admin,$this->application,1,'issue','Software-only review while owner waits109');
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID',$this->processOutput($p));
        $this->assertSame($expected,$this->snapshot());
        $this->assertDatabaseCount('course_certificates',1);
    }
}
