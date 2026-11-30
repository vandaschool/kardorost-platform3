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

class CertificateCurrentReadAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    private CourseCertificate $certificate;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real shared certificate read locks require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id])->fresh();
        $lesson = Lesson::factory()->create(['course_section_id' => CourseSection::factory()->create(['course_id' => $this->enrollment->course_id])->id]);
        LessonProgress::create(['enrollment_id' => $this->enrollment->id, 'lesson_id' => $lesson->id, 'completed_at' => now()]);
        $service = app(Certification::class);
        $service->configure($this->admin, $this->enrollment->cohort, ['revision' => 0, 'enabled' => true, 'title' => 'Software-only certificate110', 'issuer' => 'Software-only issuer; no official validity', 'lesson_ids' => [$lesson->id], 'session_ids' => [], 'assignment_ids' => [], 'attendance_percent' => 100, 'score_percent' => 70, 'require_settled' => false, 'reviewed' => true]);
        $application = $service->request($this->student, $this->enrollment, 1, $this->student->name);
        $this->certificate = $service->review($this->admin, $application, 1, 'issue', 'Synthetic software-only evidence110');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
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

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'certificate_policies', 'certificate_requests', 'course_certificates', 'certificate_visibility_events', 'audit_events', 'notifications', 'courses', 'cohorts', 'enrollments', 'lesson_progress', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $page, ?User $actor, string $barrier = 'courses'): Process
    {
        $args = ['actor' => $actor?->id, 'enrollment' => $this->enrollment->id, 'token' => $this->certificate->verification_token];
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$args=json_decode($argv[1],true,flags:JSON_THROW_ON_ERROR);$page=$argv[2];$actor=$args['actor']?\App\Models\User::findOrFail($args['actor']):null;$actor?->load('roles');$enrollment=\App\Models\Enrollment::findOrFail($args['enrollment']);$enrollment->load('course','cohort','user');$request=\Illuminate\Http\Request::create('/certificates','GET');$request->headers->set('X-Inertia','true');$request->setUserResolver(fn()=>$actor);$seen=false;$barrier='"'.$argv[3].'"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen,$barrier){if(!$seen&&str_contains($sql,$barrier)&&str_contains($sql,'for share')){$seen=true;echo "READ_WAIT\n";flush();}});try{$controller=app(\App\Http\Controllers\CertificateController::class);$service=app(\App\Services\Certification::class);$result=match($page){'policies'=>$controller->policies($request),'admin'=>$controller->admin($request,$service),'student'=>$controller->index($request,$service),'enrollment'=>$controller->enrollment($request,$enrollment,$service),'verify'=>$controller->verify($request,$args['token'],$service)};if($result instanceof \Inertia\Response)$result=$result->toResponse($request);$data=json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);$props=$data['props'];$certificate=$props['certificate']??[];echo 'OK:'.json_encode(['page'=>$data['component'],'public'=>$props['public_enabled']??null,'status'=>$certificate['status']??null,'can_request'=>$props['can_request']??null,'can_manage_visibility'=>$props['can_manage_visibility']??null,'private_fields_present'=>(bool)array_intersect(['enrollment_id','evidence','policy','review_note','revocation_reason','phone','user_id'],array_keys($certificate)),'private_reason_leaked'=>str_contains($result->getContent(),'private software-only revocation110')],JSON_THROW_ON_ERROR);}catch(\Illuminate\Database\Eloquent\ModelNotFoundException){echo 'HTTP:404';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, json_encode($args, JSON_THROW_ON_ERROR), $page, $barrier], base_path(), null, null, 20);
    }

    private function wait(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'READ_WAIT')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "READ_WAIT\n") + strlen("READ_WAIT\n"));
        } finally {
            $process->stop();
        }
    }

    public static function currentAuthority(): array
    {
        $cases = [];
        foreach (['policies', 'admin', 'enrollment'] as $page) {
            foreach (['activity', 'role', 'verified'] as $change) {
                foreach ($page === 'enrollment' ? ['courses', 'users'] : ['users'] as $barrier) {
                    $cases['admin_'.$page.'_'.$change.'_'.$barrier] = [$page, 'admin', $change, $barrier, 403];
                }
            }
        }
        foreach (['activity', 'role', 'verified'] as $change) {
            $cases['student_list_'.$change] = ['student', 'student', $change, 'users', 403];
        }
        foreach (['courses', 'users'] as $barrier) {
            foreach (['activity', 'verified'] as $change) {
                $cases['owner_detail_'.$change.'_'.$barrier] = ['enrollment', 'student', $change, $barrier, 403];
            }
            foreach (['admin', 'student'] as $actor) {
                $cases['private_verify_'.$actor.'_activity_'.$barrier] = ['verify', $actor, 'activity', $barrier, 404];
            }
            $cases['private_verify_admin_role_'.$barrier] = ['verify', 'admin', 'role', $barrier, 404];
        }

        return $cases;
    }

    #[DataProvider('currentAuthority')]
    public function test_waiting_private_reads_require_current_authority(string $page, string $kind, string $change, string $barrier, int $status): void
    {
        if ($page === 'verify') {
            app(Certification::class)->visibility($this->student, $this->certificate, 1, false, false);
        }
        $actor = $kind === 'admin' ? $this->admin : $this->student;
        $process = $this->process($page, $actor, $barrier);
        DB::beginTransaction();
        try {
            if ($barrier === 'users') {
                User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            } else {
                Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            }
            $this->wait($process);
            match ($change) {
                'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
                'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
                'role' => $actor->roles()->sync(Role::where('key', $kind === 'admin' ? 'student' : 'org_admin')->pluck('id')),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('HTTP:'.$status, $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public static function ownerRoleCases(): array
    {
        return [['enrollment', 'courses'], ['enrollment', 'users'], ['verify', 'courses'], ['verify', 'users']];
    }

    #[DataProvider('ownerRoleCases')]
    public function test_active_owner_keeps_private_detail_and_verification_after_role_loss(string $page, string $barrier): void
    {
        app(Certification::class)->visibility($this->student, $this->certificate, 1, false, false);
        $process = $this->process($page, $this->student, $barrier);
        DB::beginTransaction();
        try {
            if ($barrier === 'users') {
                User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            } else {
                Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            }
            $this->wait($process);
            $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $result = json_decode(substr($out, 3), true);
        if ($page === 'enrollment') {
            $this->assertFalse($result['can_request']);
            $this->assertTrue($result['can_manage_visibility']);
        } else {
            $this->assertFalse($result['public']);
            $this->assertFalse($result['private_fields_present']);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function sourceAndConsentCases(): array
    {
        return [['close'], ['reopen'], ['revoke'], ['certificate_parent'], ['owner_detail'], ['owner_verify'], ['course_parent']];
    }

    #[DataProvider('sourceAndConsentCases')]
    public function test_waiting_reads_use_current_consent_status_owner_and_parent_binding(string $change): void
    {
        if ($change === 'reopen' || $change === 'owner_verify') {
            app(Certification::class)->visibility($this->student, $this->certificate, 1, false, false);
            $this->certificate->refresh();
        }
        $other = in_array($change, ['certificate_parent', 'owner_detail', 'owner_verify'], true) ? Enrollment::factory()->create() : null;
        $newCourse = $change === 'course_parent' ? Course::factory()->create() : null;
        $page = in_array($change, ['owner_detail', 'course_parent'], true) ? 'enrollment' : 'verify';
        $actor = in_array($change, ['owner_detail', 'owner_verify'], true) ? $this->student : null;
        if ($change === 'course_parent') {
            $actor = $this->admin;
        }
        $process = $this->process($page, $actor);
        DB::beginTransaction();
        try {
            Course::whereKey($this->enrollment->course_id)->lockForUpdate()->firstOrFail();
            $this->wait($process);
            match ($change) {
                'close' => app(Certification::class)->visibility($this->student, $this->certificate, 1, false, false),
                'reopen' => app(Certification::class)->visibility($this->student, $this->certificate, 2, true, true),
                'revoke' => app(Certification::class)->revoke($this->admin, $this->certificate, 1, 'private software-only revocation110'),
                'certificate_parent' => CourseCertificate::whereKey($this->certificate->id)->update(['enrollment_id' => $other->id]),
                'owner_detail','owner_verify' => Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $other->user_id]),
                'course_parent' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $newCourse->id]),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        if (in_array($change, ['close', 'certificate_parent', 'owner_verify', 'course_parent'], true)) {
            $this->assertSame('HTTP:404', $out);
        } elseif ($change === 'owner_detail') {
            $this->assertSame('HTTP:403', $out);
        } else {
            $this->assertStringStartsWith('OK:', $out);
            $data = json_decode(substr($out, 3), true);
            $this->assertTrue($data['public']);
            $this->assertSame($change === 'revoke' ? 'revoked' : 'issued',$data['status']);
            $this->assertFalse($data['private_fields_present']);
            $this->assertFalse($data['private_reason_leaked']);
        }
        $this->assertSame($before,$this->snapshot());
    }
}
