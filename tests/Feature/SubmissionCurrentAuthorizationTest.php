<?php

namespace Tests\Feature;

use App\Http\Controllers\SubmissionController;
use App\Models\Assignment;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\LearningAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SubmissionCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Enrollment $enrollment;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('learning');
        Http::preventStrayRequests();
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->student->load('roles');
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        $this->actingAs($this->student);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'courses', 'cohorts', 'payments', 'payment_allocations', 'installments', 'organization_licenses', 'organization_seats', 'lesson_progress', 'learning_reward_events', 'audit_events', 'notifications'] as $table) {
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

    private function attempt(): void
    {
        $request = Request::create('/learning/'.$this->enrollment->id.'/assignments/'.$this->assignment->id.'/submit', 'POST', ['body' => 'SOFTWARE-ONLY-CURRENT-SUBMISSION-124', 'expected_version' => 0], [], ['file' => UploadedFile::fake()->create('software-answer124.pdf', 20, 'application/pdf')]);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $this->student);
        app(SubmissionController::class)->store($request, $this->enrollment, $this->assignment, app(LearningAccess::class));
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['verified'], ['role']];
    }

    #[DataProvider('authorityChanges')]
    public function test_stale_student_cannot_create_response_file_or_audit_after_current_authority_is_lost(string $change): void
    {
        match ($change) {
            'activity' => User::whereKey($this->student->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->student->id)->update(['phone_verified_at' => null]),
            'role' => $this->student->roles()->sync(Role::where('key', 'coach')->pluck('id')),
        };
        $before = $this->snapshot();
        try {
            $this->attempt();
            $this->fail('A current active verified student is required before any file or response write.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function parentChanges(): array
    {
        return [['owner'], ['status'], ['assignment_cohort'], ['enrollment_course']];
    }

    #[DataProvider('parentChanges')]
    public function test_parent_change_after_initial_guard_cannot_create_response_file_or_audit(string $change): void
    {
        $other = User::factory()->create();
        $cohort = Cohort::factory()->create();
        $course = Course::factory()->create();
        $changed = false;
        $before = null;
        Validator::resolver(function ($translator, $data, $rules, $messages, $attributes) use ($change, $other, $cohort, $course, &$changed, &$before) {
            $validator = new \Illuminate\Validation\Validator($translator, $data, $rules, $messages, $attributes);
            $validator->after(function () use ($change, $other, $cohort, $course, &$changed, &$before): void {
                if ($changed) {
                    return;
                }
                $changed = true;
                match ($change) {
                    'owner' => Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $other->id]),
                    'status' => Enrollment::whereKey($this->enrollment->id)->update(['status' => 'cancelled']),
                    'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $cohort->id]),
                    'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $course->id]),
                };
                $before = $this->snapshot();
            });

            return $validator;
        });
        try {
            $this->attempt();
            $this->fail('Fresh authorized parent binding is required before writing the response.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertTrue($changed);
        $this->assertNotNull($before);
        $this->assertSame($before, $this->snapshot());
    }
}
