<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseCoachState;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseCoachAssignments;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminDirectoryCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $coach;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current directory account and parent lock ordering require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->coach = $this->user('coach');
        $this->course = Course::factory()->create(['coach_id' => $this->coach->id]);
        Organization::factory()->create();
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
            CourseCoachState::query()->delete();
        }
        parent::tearDown();
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $section): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$request=\Illuminate\Http\Request::create('/admin/'.$argv[2],'GET');$request->headers->set('X-Inertia','true');$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);$backend=(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id;echo 'BACKEND:'.$backend."\n";flush();$waiting=false;$locked=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});\Illuminate\Support\Facades\DB::listen(function($query)use(&$locked){if(!$locked&&str_contains($query->sql,'"users"')&&str_contains($query->sql,'for share')){$locked=true;echo "LOCKED\n";flush();}});try{$result=app(\App\Http\Controllers\PanelController::class)->admin($request,$argv[2])->toResponse($request);$data=json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);echo 'OK:'.json_encode(['rows'=>count($data['props'][$argv[2]]),'total'=>$data['props']['pagination']['total'],'first_coach'=>$data['props']['courses'][0]['coach_id']??null],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, $section], base_path(), null, null, 20);
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return preg_replace('/^(?:WAIT|LOCKED|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function currentReaders(): array
    {
        $cases = [];
        foreach (['courses', 'organizations'] as $section) {
            foreach (['activity', 'role', 'verified'] as $change) {
                $cases[$section.'_'.$change] = [$section, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('currentReaders')]
    public function test_waiting_directory_materialization_rechecks_current_active_verified_full_admin(string $section, string $change): void
    {
        $process = $this->process($section);
        DB::beginTransaction();
        try {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $process->start();
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput());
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
            $this->assertTrue($blocked, 'The child must actually wait on the held account row, not deny from a missing request user.');
            match ($change) {
                'activity' => User::whereKey($this->admin->id)->update(['is_active' => false]),'verified' => User::whereKey($this->admin->id)->update(['phone_verified_at' => null]),'role' => $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'))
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

    public function test_directory_account_read_lock_and_course_assignment_finish_without_an_inverted_parent_lock_cycle(): void
    {
        $other = $this->user('coach');
        $service = app(CourseCoachAssignments::class);
        $source = $service->editor($this->course);
        $process = $this->process('courses');
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $process->start();
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "LOCKED\n")), $process->getErrorOutput());
            $this->assertTrue($service->assign($this->admin, $this->course, $source['revision'], $source['fingerprint'], $other->id, true));
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $result = json_decode(substr($out, 3), true);
        $this->assertSame(1, $result['rows']);
        $this->assertSame(1, $result['total']);
        $this->assertSame($this->coach->id, $result['first_coach']);
        $this->assertSame($other->id, $this->course->fresh()->coach_id);
        $this->assertSame(1, CourseCoachState::sole()->revision);
    }
}
