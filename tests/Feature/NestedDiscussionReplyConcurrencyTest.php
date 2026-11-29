<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseDiscussion;
use App\Models\DiscussionPost;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseDiscussions;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class NestedDiscussionReplyConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $student;

    private User $coach;

    private User $admin;

    private Cohort $cohort;

    private CourseDiscussion $discussion;

    private DiscussionPost $root;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual reply/moderation/access row-lock races require PostgreSQL.');
        }
        foreach (['student', 'coach', 'admin'] as $role) {
            $this->{$role} = User::factory()->create();
            $this->{$role}->roles()->attach(Role::where('key', $role)->value('id'));
        }
        $this->cohort = Cohort::factory()->create(['course_id' => Course::factory()->create(['coach_id' => $this->coach->id])->id]);
        Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $this->cohort->id]);
        $this->discussion = app(CourseDiscussions::class)->create($this->student, $this->cohort, ['title' => 'Software-only nested race98', 'body' => 'Software-only parent98', 'kind' => 'question', 'request_key' => (string) Str::uuid()]);
        $this->root = $this->discussion->posts()->sole();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::table('discussion_post_revisions')->delete();
            DiscussionPost::orderByDesc('id')->get()->each->delete();
            CourseDiscussion::query()->delete();
        }
        parent::tearDown();
    }

    private function process(User $actor, ?string $key = null): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"courses"')&&str_contains($sql,'for update')){$seen=true;echo "COURSE_LOCK\n";flush();}});try{$p=app(\App\Services\CourseDiscussions::class)->reply(\App\Models\User::findOrFail((int)$argv[1]),\App\Models\CourseDiscussion::findOrFail((int)$argv[2]),'Software-only child98',$argv[3],(int)$argv[4]);echo 'FINISHED:'.$p->id;}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $actor->id, (string) $this->discussion->id, $key ?? (string) Str::uuid(), (string) $this->root->id], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'COURSE_LOCK')), $process->getErrorOutput());
    }

    public function test_parent_hidden_while_reply_waits_is_rechecked_before_creating_any_child(): void
    {
        $process = $this->process($this->coach);
        try {
            DB::transaction(function () use ($process): void {
                Course::whereKey($this->cohort->course_id)->lockForUpdate()->firstOrFail();
                $this->waitAtLock($process);
                app(CourseDiscussions::class)->moderatePost($this->admin, $this->root, 1, true, 'Software-only moderation98');
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith('INVALID', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->assertDatabaseCount('discussion_posts', 1);
        $this->assertSame(0, AuditEvent::where('action', 'discussion.replied')->count());
        $this->assertSame(2, $this->root->fresh()->revision);
    }

    public function test_two_same_uuid_targeted_replies_create_one_post_revision_audit_and_notification(): void
    {
        $key = (string) Str::uuid();
        $processes = [$this->process($this->coach, $key), $this->process($this->coach, $key)];
        $notifications = DB::table('notifications')->count();
        try {
            DB::transaction(function () use ($processes): void {
                Course::whereKey($this->cohort->course_id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->waitAtLock($process);
                }
            });
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertStringContainsString('FINISHED:', $process->getOutput());
            }
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
        $this->assertDatabaseCount('discussion_posts', 2);
        $this->assertDatabaseCount('discussion_post_revisions', 2);
        $this->assertSame(1, AuditEvent::where('action', 'discussion.replied')->count());
        $this->assertSame($notifications + 1, DB::table('notifications')->count());
        $this->assertSame($this->root->id, DiscussionPost::latest('id')->firstOrFail()->parent_post_id);
    }

    public function test_membership_revoked_while_reply_waits_is_rechecked_before_target_disclosure(): void
    {
        $process = $this->process($this->student);
        try {
            DB::transaction(function () use ($process): void {
                Course::whereKey($this->cohort->course_id)->lockForUpdate()->firstOrFail();
                $this->waitAtLock($process);
                Enrollment::where('cohort_id', $this->cohort->id)->where('user_id', $this->student->id)->update(['status' => 'cancelled']);
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith('HTTP:403', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->assertDatabaseCount('discussion_posts', 1);
        $this->assertSame(0, AuditEvent::where('action', 'discussion.replied')->count());
    }
}
