<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSurvey;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\SurveyPublication;
use App\Models\SurveyResponse;
use App\Models\User;
use App\Services\CourseSurveys;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SurveyAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private CourseSurvey $survey;

    private SurveyPublication $publication;

    private User $admin;

    private User $student;

    private SurveyResponse $response;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Survey authorization while waiting for real row locks requires PostgreSQL.');
        }
        $this->survey = CourseSurvey::factory()->create();
        foreach (['admin', 'student'] as $role) {
            $this->{$role} = User::factory()->create();
            $this->{$role}->roles()->attach(Role::where('key', $role)->value('id'));
        }
        Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $this->survey->cohort_id, 'course_id' => $this->survey->cohort->course_id]);
        $service = app(CourseSurveys::class);
        $this->publication = $service->publish($this->admin, $this->survey, 1, null, null);
        $this->response = $service->start($this->student, $this->publication);
        $service->save($this->student, $this->response, 1, ['quality' => 4], true);
        $this->survey->refresh();
        $service->draft($this->admin, $this->survey, $this->survey->revision, [...$this->survey->draft, 'title' => 'Next immutable survey edition']);
        $this->survey->refresh();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            SurveyResponse::query()->delete();
            SurveyPublication::query()->delete();
            CourseSurvey::query()->delete();
        }
        parent::tearDown();
    }

    public static function cases(): array
    {
        return [
            'create_activity' => ['create', 'activity'],
            'draft_activity' => ['draft', 'activity'],
            'publish_activity' => ['publish', 'activity'],
            'availability_activity' => ['availability', 'activity'],
            'receiving_activity' => ['receiving', 'activity'],
            'report_activity' => ['report', 'activity'],
            'report_assignment' => ['report', 'assignment'],
            'export_assignment' => ['export', 'assignment'],
            'existing_start_role' => ['start', 'role'],
            'final_replay_role' => ['submit', 'role'],
        ];
    }

    private function snapshot(): array
    {
        return collect(['course_surveys', 'survey_publications', 'survey_responses', 'audit_events', 'payments', 'enrollments', 'lesson_progress', 'learning_reward_events', 'certificate_requests', 'course_certificates'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
    }

    #[DataProvider('cases')]
    public function test_waiting_operation_rechecks_current_authorization_before_data_or_audit(string $operation, string $change): void
    {
        $actor = in_array($operation, ['start', 'submit'], true) ? $this->student : ($change === 'assignment' ? User::findOrFail($this->survey->cohort->course->coach_id) : $this->admin);
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$user=\App\Models\User::findOrFail((int)$argv[2]);$user->load('roles');$survey=\App\Models\CourseSurvey::with('cohort.course')->findOrFail((int)$argv[3]);$publication=\App\Models\SurveyPublication::with('survey.cohort.course')->findOrFail((int)$argv[4]);$response=\App\Models\SurveyResponse::with('publication.survey.cohort.course','enrollment')->findOrFail((int)$argv[5]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"courses"')&&(str_contains($sql,'for update')||str_contains($sql,'for share'))){$seen=true;echo "COURSE_LOCK\n";flush();}});$service=app(\App\Services\CourseSurveys::class);try{match($argv[1]){'create'=>$service->create($user,$survey->cohort,'Must not be created'),'draft'=>$service->draft($user,$survey,$survey->revision,[...$survey->draft,'title'=>'Must not be saved']),'publish'=>$service->publish($user,$survey,$survey->revision,null,null),'availability'=>$service->availability($user,$survey,$survey->revision,false),'receiving'=>$service->receiving($user,$publication,1,false),'report'=>$service->report($user,$publication),'export'=>app(\App\Services\SurveyExports::class)->prepare($user,$publication,'summary'),'start'=>$service->start($user,$publication),'submit'=>$service->save($user,$response,1,['quality'=>1],true)};echo 'UNEXPECTED_SUCCESS';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;
        $process = new Process([PHP_BINARY, '-r', $code, $operation, (string) $actor->id, (string) $this->survey->id, (string) $this->publication->id, (string) $this->response->id], base_path(), null, null, 20);
        $expected = null;
        try {
            DB::transaction(function () use ($process, $actor, $change, &$expected): void {
                Course::whereKey($this->survey->cohort->course_id)->lockForUpdate()->firstOrFail();
                $process->start();
                $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'COURSE_LOCK')), $process->getErrorOutput());
                match ($change) {
                    'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
                    'role' => $actor->roles()->sync(Role::where('key', 'org_admin')->pluck('id')),
                    'assignment' => Course::whereKey($this->survey->cohort->course_id)->update(['coach_id' => null]),
                };
                $expected = $this->snapshot();
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith('HTTP:403', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->assertEquals($expected, $this->snapshot());
    }
}
