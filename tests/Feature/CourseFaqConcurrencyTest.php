<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseFaq;
use App\Models\CourseFaqPublication;
use App\Models\CourseFaqWithdrawal;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseFaqs;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseFaqConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private Course $course;

    private CourseFaq $faq;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual FAQ publication and current-account races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $this->course = Course::factory()->create(['is_published' => true]);
        $service = app(CourseFaqs::class);
        $this->faq = $service->save($this->admin, $this->course, 0, [['question' => 'Software-only question103', 'answer' => 'Software-only answer103']]);
        $service->publish($this->admin, $this->course, 1, true);
        $service->save($this->admin, $this->course, 2, [['question' => 'Software-only next question103', 'answer' => 'Software-only next answer103']]);
        $this->faq->refresh();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseFaqWithdrawal::query()->delete();
            CourseFaqPublication::query()->delete();
            CourseFaq::query()->delete();
        }
        parent::tearDown();
    }

    private function process(string $operation = 'publish'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$course=\App\Models\Course::findOrFail((int)$argv[2]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"courses"')&&str_contains($sql,'for update')){$seen=true;echo "COURSE_LOCK\n";flush();}});try{$s=app(\App\Services\CourseFaqs::class);match($argv[3]){'save'=>$s->save($actor,$course,3,[]),'publish'=>$s->publish($actor,$course,3,true),'close'=>$s->availability($actor,$course,3,false,false,'Software-only race closure')};echo 'SUCCESS';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, (string) $this->course->id, $operation], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'COURSE_LOCK')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "COURSE_LOCK\n") + strlen("COURSE_LOCK\n"));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    private function snapshot(): array
    {
        return collect(['course_faqs', 'course_faq_publications', 'course_faq_withdrawals', 'audit_events', 'enrollments', 'payments', 'lesson_progress', 'assessment_attempts', 'learning_reward_events', 'course_certificates'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->all()])->all();
    }

    public static function authorizationCases(): array
    {
        return [['save', 'active'], ['publish', 'active'], ['close', 'active'], ['save', 'role'], ['publish', 'role'], ['close', 'role']];
    }

    #[DataProvider('authorizationCases')]
    public function test_waiting_admin_write_rechecks_current_account_and_role(string $operation, string $change): void
    {
        $process = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($process, $change, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            if ($change === 'active') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
            }
            $expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_two_same_revision_publications_create_only_one_edition_and_audit(): void
    {
        $processes = [$this->process(), $this->process()];
        DB::transaction(function () use ($processes): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $process) {
                $this->waitAtLock($process);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        sort($results);
        $this->assertSame(['INVALID', 'SUCCESS'], $results);
        $this->assertDatabaseCount('course_faq_publications', 2);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'course_faq.published')->count());
        $this->assertSame(2, $this->faq->fresh()->current_version);
    }

    public function test_closure_while_publication_waits_prevents_stale_reopening(): void
    {
        $process = $this->process();
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            app(CourseFaqs::class)->availability($this->admin, $this->course, 3, false, false, 'Private closure while stale publication waits');
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
        $this->assertFalse($this->faq->fresh()->available);
        $this->assertSame([], app(CourseFaqs::class)->publicItems($this->course));
    }
}
