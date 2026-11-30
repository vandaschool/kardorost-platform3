<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\CourseReviewPublication;
use App\Models\CourseReviewSubmission;
use App\Models\CourseReviewWithdrawal;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseReviews;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseReviewConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $student;

    private User $admin;

    private Course $course;

    private Enrollment $enrollment;

    private CourseReview $review;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual review consent/enrollment/publication lock races require PostgreSQL.');
        }
        foreach (['student', 'admin'] as $role) {
            $this->{$role} = User::factory()->create();
            $this->{$role}->roles()->attach(Role::where('key', $role)->value('id'));
        }
        $this->course = Course::factory()->create();
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'course_id' => $this->course->id, 'cohort_id' => Cohort::factory()->create(['course_id' => $this->course->id])->id]);
        $service = app(CourseReviews::class);
        $this->review = $service->save($this->student, $this->course, ['display_name' => 'Software-only review99', 'rating' => 4, 'body' => 'Software-only review snapshot99'], 0);
        $service->submit($this->student, $this->review, 1, true);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseReview::query()->update(['current_publication_id' => null, 'latest_submission_id' => null]);
            CourseReviewWithdrawal::query()->delete();
            CourseReviewPublication::query()->delete();
            CourseReviewSubmission::query()->delete();
            CourseReview::query()->delete();
        }
        parent::tearDown();
    }

    private function process(): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"courses"')&&str_contains($sql,'for update')){$seen=true;echo "COURSE_LOCK\n";flush();}});try{app(\App\Services\CourseReviews::class)->review(\App\Models\User::findOrFail((int)$argv[1]),\App\Models\CourseReview::findOrFail((int)$argv[2]),2,'publish',null,true);echo 'PUBLISHED';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, (string) $this->review->id], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'COURSE_LOCK')), $process->getErrorOutput());
    }

    private function snapshot(): array
    {
        return collect(['course_reviews', 'course_review_submissions', 'course_review_publications', 'course_review_withdrawals', 'audit_events'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
    }

    public function test_source_enrollment_cancelled_while_publisher_waits_cannot_be_published(): void
    {
        $process = $this->process();
        $expected = null;
        try {
            DB::transaction(function () use ($process, &$expected): void {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
                $this->waitAtLock($process);
                $this->enrollment->update(['status' => 'cancelled']);
                $expected = $this->snapshot();
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith('INVALID', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->assertEquals($expected, $this->snapshot());
        $this->assertDatabaseCount('course_review_publications', 0);
    }

    public function test_owner_withdrawal_while_publisher_waits_preserves_consent_revocation(): void
    {
        $process = $this->process();
        $expected = null;
        try {
            DB::transaction(function () use ($process, &$expected): void {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
                $this->waitAtLock($process);
                app(CourseReviews::class)->withdraw($this->student, $this->review->fresh(), 2);
                $expected = $this->snapshot();
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith('INVALID', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->assertEquals($expected, $this->snapshot());
        $this->assertFalse($this->review->fresh()->public_enabled);
        $this->assertDatabaseCount('course_review_withdrawals', 1);
    }

    public function test_simultaneous_same_version_admin_actions_create_one_frozen_publication(): void
    {
        $processes = [$this->process(), $this->process()];
        $results = [];
        try {
            DB::transaction(function () use ($processes): void {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->waitAtLock($process);
                }
            });
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = str_ends_with($process->getOutput(), 'PUBLISHED') ? 'PUBLISHED' : 'INVALID';
            }
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
        sort($results);
        $this->assertSame(['INVALID', 'PUBLISHED'], $results);
        $this->assertDatabaseCount('course_review_publications', 1);
        $this->assertSame(1, $this->review->fresh()->current_version);
        $this->assertSame(1, AuditEvent::where('action', 'course_review.published')->count());
    }
}
