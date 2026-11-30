<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\OrganizationLicense;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StudentLearningDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->student = $this->user('student');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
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

    public function test_only_twenty_owned_enrollments_and_their_page_progress_are_materialized_in_stable_id_order(): void
    {
        $rows = Enrollment::factory()->count(45)->create(['user_id' => $this->student->id, 'created_at' => now()->startOfSecond()]);
        Enrollment::factory()->count(3)->create(['user_id' => $this->user('student')->id]);
        $ids = $rows->pluck('id')->sortDesc()->values()->all();
        $before = $this->snapshot();
        foreach ([1, 2, 3] as $page) {
            $expected = array_slice($ids, ($page - 1) * 20, 20);
            $this->actingAs($this->student)->get('/learning?page='.$page.'&per_page=9999')->assertOk()->assertInertia(fn (Assert $p) => $p->has('enrollments', count($expected))->where('enrollments', fn ($data) => collect($data)->pluck('id')->all() === $expected)->where('pagination.total', 45)->where('pagination.per_page', 20)->where('pagination.current_page', $page)->where('progress', fn ($data) => collect($data)->keys()->map(fn ($id) => (int) $id)->all() === $expected)->missing('pagination.data'));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_course_or_cohort_text_search_stays_grouped_inside_the_owner_scope_and_combines_with_status_and_id(): void
    {
        $course = Course::factory()->create(['title' => 'عنوان ویژه۱۱۴']);
        $cohort = Cohort::factory()->create(['course_id' => $course->id, 'title' => 'نوبت دقیق۱۱۴']);
        $target = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id, 'status' => 'pending_payment', 'amount' => 777700]);
        Enrollment::factory()->create(['user_id' => $this->user('student')->id, 'cohort_id' => $cohort->id, 'status' => 'pending_payment']);
        foreach (['ویژه', 'دقیق'] as $q) {
            $this->actingAs($this->student)->get('/learning?'.http_build_query(['q' => $q, 'status' => 'pending_payment', 'id' => $target->id, 'funding' => 'personal']))->assertOk()->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $target->id)->where('enrollments.0.amount', 777700)->where('pagination.total', 1)->has('progress', 0));
        }
        $this->get('/learning?'.http_build_query(['q' => 'دقیق']))->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $target->id));
    }

    public function test_funding_filters_keep_the_original_organization_source_without_exposing_contract_fields(): void
    {
        $license = OrganizationLicense::factory()->create();
        $covered = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $license->cohort_id, 'organization_license_id' => $license->id, 'payment_plan' => 'organization', 'amount' => 0]);
        $personal = Enrollment::factory()->create(['user_id' => $this->student->id, 'amount' => 123400]);
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/learning?funding=organization')->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $covered->id)->where('enrollments.0.organization_license.organization.name', $license->organization->name)->missing('enrollments.0.organization_license.contract_reference')->where('enrollments.0.amount', 0));
        $this->get('/learning?funding=personal')->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $personal->id)->where('enrollments.0.amount', 123400));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_literal_symbols_case_and_quotes_are_text_and_other_owners_ids_remain_empty(): void
    {
        $course = Course::factory()->create(['title' => "Literal 50%_! O'Reilly 0 all"]);
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);
        $target = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id]);
        $other = Enrollment::factory()->create(['user_id' => $this->user('student')->id, 'cohort_id' => $cohort->id]);
        Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => Cohort::factory()->create(['course_id' => Course::factory()->create(['title' => 'غیرمرتبط۱۱۴'])->id])->id]);
        foreach (['50%_!', "o'reilly", '0', 'all'] as $q) {
            $this->actingAs($this->student)->get('/learning?'.http_build_query(['q' => $q]))->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $target->id)->where('filters.q', $q));
        }
        foreach ([['q' => "' OR 1=1 --"], ['id' => $other->id]] as $q) {
            $this->get('/learning?'.http_build_query($q))->assertInertia(fn (Assert $p) => $p->has('enrollments', 0)->where('pagination.total', 0)->has('progress', 0));
        }
    }

    public function test_filters_and_persian_numbers_are_kept_in_links_and_out_of_range_pages_remain_empty(): void
    {
        $rows = Enrollment::factory()->count(23)->create(['user_id' => $this->student->id]);
        $id = $rows->first()->id;
        $number = strtr((string) $id, array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
        $this->actingAs($this->student)->get('/learning?'.http_build_query(['id' => $number, 'page' => '١']))->assertInertia(fn (Assert $p) => $p->has('enrollments', 1)->where('enrollments.0.id', $id)->where('filters.id', (string) $id)->where('pagination.current_page', 1));
        $this->get('/learning?status=active&funding=personal')->assertInertia(fn (Assert $p) => $p->where('pagination.next_page_url', fn ($url) => str_contains($url, 'status=active') && str_contains($url, 'funding=personal') && str_contains($url, 'page=2')));
        $this->get('/learning?page=9999')->assertInertia(fn (Assert $p) => $p->has('enrollments', 0)->has('progress', 0)->where('pagination.total', 23)->where('pagination.current_page', 9999));
    }

    public function test_active_page_progress_preserves_the_same_self_reported_completion_and_hides_other_pages(): void
    {
        $rows = Enrollment::factory()->count(21)->create(['user_id' => $this->student->id]);
        $first = $rows->first();
        $lesson = Lesson::factory()->create(['course_section_id' => CourseSection::factory()->create(['course_id' => $first->course_id])->id]);
        LessonProgress::create(['enrollment_id' => $first->id, 'lesson_id' => $lesson->id, 'completed_at' => now()]);
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/learning')->assertInertia(fn (Assert $p) => $p->missing('progress.'.$first->id));
        $this->get('/learning?page=2')->assertInertia(fn (Assert $p) => $p->where('progress.'.$first->id.'.total', 1)->where('progress.'.$first->id.'.completed', 1)->where('progress.'.$first->id.'.percent', 100));
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFilters(): array
    {
        return [['page', 0], ['page', 1000001], ['id', -1], ['id', 'other'], ['status', 'unknown'], ['funding', 'unknown'], ['q', str_repeat('x', 151)], ['q', ['array']], ['q', "hidden\0text"]];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_do_not_return_private_learning_data(string $field, mixed $value): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->student)->getJson('/learning?'.http_build_query([$field => $value]))->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_learning_list_checks_the_current_account_after_a_stale_initial_context(string $change): void
    {
        $actor = $this->student;
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'coach')->pluck('id')),
        };
        $request = Request::create('/learning');
        $request->setUserResolver(fn () => $actor);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->learning($request);
            $this->fail('Learning list needs current active verified student authority.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
