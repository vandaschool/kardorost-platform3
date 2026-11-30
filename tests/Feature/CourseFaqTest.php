<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseFaq;
use App\Models\CourseFaqWithdrawal;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseFaqs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CourseFaqTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    private CourseFaqs $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->course = Course::factory()->create(['is_published' => true]);
        $this->service = app(CourseFaqs::class);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function items(string $suffix = 'public'): array
    {
        return [['question' => 'Software question '.$suffix, 'answer' => 'Software answer '.$suffix.' <img src=x onerror="window.faqXss=1">'], ['question' => 'Second software question '.$suffix, 'answer' => "Second answer\nwith a new line"]];
    }

    private function published(): CourseFaq
    {
        $faq = $this->service->save($this->admin, $this->course, 0, $this->items());
        $this->service->publish($this->admin, $this->course, $faq->revision, true);

        return $faq->fresh();
    }

    private function snapshot(): array
    {
        return collect(['course_faqs', 'course_faq_publications', 'course_faq_withdrawals', 'audit_events'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    private function invalid(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Invalid or stale FAQ write must fail.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_zero_state_and_staff_gets_do_not_create_draft_or_audit(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get('/admin/course-faqs')->assertOk()->assertInertia(fn (Assert $p) => $p->component('AdminCourseFaqs')->has('courses.data', 1)->where('courses.data.0.faq', null));
        $this->get('/admin/course-faqs/'.$this->course->id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('CourseFaqEditor')->where('faq', null)->where('currentItems', null));
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee('data-public-course-faqs', false);
        $this->assertSame([], $this->service->publicItems($this->course));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_draft_is_encrypted_and_explicit_review_publishes_only_saved_canonical_text(): void
    {
        $items = $this->items();
        $faq = $this->service->save($this->admin, $this->course, 0, [[...$items[0], 'question' => '  '.$items[0]['question'].'  ', 'private' => 'not-published'], $items[1]]);
        $this->assertStringNotContainsString($items[0]['question'], $faq->getRawOriginal('draft'));
        $this->assertSame($items, $faq->draft);
        $this->assertSame([], $this->service->publicItems($this->course));
        $this->invalid(fn () => $this->service->publish($this->admin, $this->course, 1, false));
        $this->service->publish($this->admin, $this->course, 1, true);
        $this->assertSame($items, $this->service->publicItems($this->course));
        $definition = $faq->publications()->firstOrFail()->definition;
        $this->assertSame(['schema', 'faq_id', 'course_id', 'items'], array_keys($definition));
        $this->assertSame($items, $definition['items']);
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertSee('data-public-course-faqs', false)->assertSee($items[0]['answer'])->assertDontSee('<img src=x', false)->assertDontSee('not-published');
    }

    public function test_private_edits_order_and_empty_draft_preserve_frozen_publication(): void
    {
        $faq = $this->published();
        $first = $faq->publications()->firstOrFail()->getAttributes();
        $this->service->save($this->admin, $this->course, 2, array_reverse($this->items('private')));
        $this->assertSame($this->items(), $this->service->publicItems($this->course));
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee('Software question private');
        $this->service->publish($this->admin, $this->course, 3, true);
        $this->assertSame(array_reverse($this->items('private')), $this->service->publicItems($this->course));
        $this->assertSame($first, $faq->publications()->where('number', 1)->firstOrFail()->getAttributes());
        $this->service->save($this->admin, $this->course, 4, []);
        $this->invalid(fn () => $this->service->publish($this->admin, $this->course, 5, true));
        $this->assertSame(array_reverse($this->items('private')), $this->service->publicItems($this->course));
    }

    public function test_close_requires_private_reason_and_reopening_requires_review_of_same_publication(): void
    {
        $faq = $this->published();
        $public = $faq->publications()->firstOrFail()->getAttributes();
        $this->invalid(fn () => $this->service->availability($this->admin, $this->course, 2, false, false));
        $this->service->availability($this->admin, $this->course, 2, false, false, 'Private closure reason103');
        $withdrawal = CourseFaqWithdrawal::firstOrFail();
        $this->assertSame('Private closure reason103', $withdrawal->reason);
        $this->assertStringNotContainsString('Private closure reason103', $withdrawal->getRawOriginal('reason'));
        $this->assertStringNotContainsString('Private closure reason103', json_encode(DB::table('audit_events')->get()));
        $this->assertSame([], $this->service->publicItems($this->course));
        $this->invalid(fn () => $this->service->availability($this->admin, $this->course, 3, true, false));
        $this->service->save($this->admin, $this->course, 3, $this->items('private-final'));
        $this->service->availability($this->admin, $this->course, 4, true, true);
        $this->assertSame($this->items(), $this->service->publicItems($this->course));
        $this->assertSame($public, $faq->publications()->firstOrFail()->getAttributes());
        $this->assertDatabaseCount('course_faq_publications', 1);
        $this->actingAs($this->admin)->get('/admin/course-faqs/'.$this->course->id)->assertOk()->assertInertia(fn (Assert $p) => $p->where('withdrawals.data.0.reason', 'Private closure reason103')->where('faq.draft', $this->items('private-final')));
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee('Private closure reason103')->assertDontSee('private-final');
    }

    public function test_duplicate_publication_stale_versions_and_wrong_course_writes_are_rejected_without_mutation(): void
    {
        $this->published();
        $this->invalid(fn () => $this->service->publish($this->admin, $this->course, 2, true));
        $this->invalid(fn () => $this->service->save($this->admin, $this->course, 0, []));
        $this->invalid(fn () => $this->service->publish($this->admin, $this->course, 1, true));
        $this->invalid(fn () => $this->service->availability($this->admin, $this->course, 1, false, false, 'Software reason'));
        $other = Course::factory()->create();
        $this->invalid(fn () => $this->service->publish($this->admin, $other, 2, true));
        $this->actingAs($this->admin)->post('/admin/course-faqs/'.$this->course->id.'/publish', ['revision' => 2, 'reviewed' => false])->assertSessionHasErrors('reviewed');
    }

    public static function invalidItems(): array
    {
        return [
            'question length' => [[['question' => 'ab', 'answer' => 'answer']]],
            'answer length' => [[['question' => 'question', 'answer' => 'ab']]],
            'blank normalized' => [[['question' => '   ', 'answer' => 'answer']]],
            'question cap' => [[['question' => str_repeat('q', 301), 'answer' => 'answer']]],
            'answer cap' => [[['question' => 'question', 'answer' => str_repeat('a', 4001)]]],
            'count cap' => [array_fill(0, 21, ['question' => 'question', 'answer' => 'answer'])],
            'not list' => [['unexpected' => ['question' => 'question', 'answer' => 'answer']]],
            'duplicate folded' => [[['question' => 'Question', 'answer' => 'answer'], ['question' => ' question ', 'answer' => 'different']]],
            'question newline' => [[['question' => "question\nnext", 'answer' => 'answer']]],
            'answer control' => [[['question' => 'question', 'answer' => "answer\0"]]],
            'wrong type' => [[['question' => ['question'], 'answer' => 'answer']]],
        ];
    }

    #[DataProvider('invalidItems')]
    public function test_invalid_inputs_leave_no_draft_or_audit(array $items): void
    {
        $this->invalid(fn () => $this->service->save($this->admin, $this->course, 0, $items));
    }

    public static function corruptions(): array
    {
        return array_map(fn ($kind) => [$kind], ['hash', 'course', 'root', 'schema', 'extra', 'future', 'number', 'items']);
    }

    #[DataProvider('corruptions')]
    public function test_invalid_public_source_stays_hidden_and_cannot_be_reenabled(string $kind): void
    {
        $faq = $this->published();
        $pub = $faq->publications()->firstOrFail();
        $definition = $pub->definition;
        if ($kind === 'course') {
            $definition['course_id']++;
        }
        if ($kind === 'root') {
            $definition['faq_id']++;
        }
        if ($kind === 'schema') {
            $definition['schema'] = 2;
        }
        if ($kind === 'extra') {
            $definition['private'] = 'leak';
        }
        if ($kind === 'items') {
            $definition['items'][0]['extra'] = 'leak';
        }
        $pub->update(['definition' => $definition, 'content_hash' => $kind === 'hash' ? str_repeat('0', 64) : hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 'published_at' => $kind === 'future' ? now()->addHour() : $pub->published_at, 'number' => $kind === 'number' ? 2 : 1]);
        $this->assertSame([], $this->service->publicItems($this->course));
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee('data-public-course-faqs', false);
        $this->service->availability($this->admin, $this->course, 2, false, false, 'Software source invalid');
        $this->invalid(fn () => $this->service->availability($this->admin, $this->course, 3, true, true));
    }

    public function test_corrupt_draft_does_not_break_public_page_and_can_be_repaired_without_rewriting_history(): void
    {
        $faq = $this->published();
        DB::table('course_faqs')->where('id', $faq->id)->update(['draft' => 'corrupt-encryption']);
        $this->assertNull($this->service->draft($faq->fresh()));
        $this->assertSame($this->items(), $this->service->publicItems($this->course));
        $this->actingAs($this->admin)->get('/admin/course-faqs/'.$this->course->id)->assertOk()->assertInertia(fn (Assert $p) => $p->where('faq.draft', null));
        $this->invalid(fn () => $this->service->publish($this->admin, $this->course, 2, true));
        $this->service->save($this->admin, $this->course, 2, $this->items('repaired'));
        $pub = $faq->publications()->firstOrFail();
        $pub->update(['content_hash' => str_repeat('0', 64)]);
        $bad = $pub->fresh()->getAttributes();
        $this->service->publish($this->admin, $this->course, 3, true);
        $this->assertSame($bad, $pub->fresh()->getAttributes());
        $this->assertSame($this->items('repaired'), $this->service->publicItems($this->course));
    }

    public function test_published_course_visibility_and_history_are_course_scoped_and_financial_learning_state_is_unchanged(): void
    {
        $tables = ['courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'lesson_progress', 'assessment_attempts', 'consultation_grants', 'coach_credentials'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->all()])->all();
        $faq = $this->published();
        $this->service->save($this->admin, $this->course, 2, $this->items('second'));
        $this->service->publish($this->admin, $this->course, 3, true);
        $this->actingAs($this->admin)->get('/admin/course-faqs/'.$this->course->id.'?version=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history.items', $this->items())->missing('versions.data.0.definition'));
        $other = Course::factory()->create();
        $this->get('/admin/course-faqs/'.$other->id.'?version=1')->assertNotFound();
        $this->get('/admin/course-faqs/'.$this->course->id.'?version=3')->assertNotFound();
        $after = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->when($t === 'courses', fn ($q) => $q->where('id', '!=', $other->id))->get()->map(fn ($r) => (array) $r)->all()])->all();
        $this->assertSame($before, $after);
        $this->course->update(['is_published' => false]);
        $this->assertSame([], $this->service->publicItems($this->course));
        $this->get('/catalog/'.$this->course->slug)->assertNotFound();
        $this->course->update(['is_published' => true]);
        $this->assertSame($this->items('second'), $this->service->publicItems($this->course));
        $this->assertSame(2, $faq->fresh()->current_version);
    }

    public function test_repair_creates_new_number_after_existing_history_and_rollback_refuses_to_drop_source(): void
    {
        $faq = $this->published();
        $pub = $faq->publications()->firstOrFail();
        $pub->update(['number' => 2]);
        $old = $pub->fresh()->getAttributes();
        $this->service->publish($this->admin, $this->course, 2, true);
        $this->assertSame(3, $faq->fresh()->current_version);
        $this->assertSame($old, $pub->fresh()->getAttributes());
        $this->assertSame($this->items(), $this->service->publicItems($this->course));
        $before = $this->snapshot();
        try {
            $migration = require database_path('migrations/2026_11_30_085819_create_course_faq_publications.php');
            $migration->down();
            $this->fail('FAQ history must prevent rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must be preserved', $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('roles')]
    public function test_other_panels_cannot_read_or_change_management(string $role): void
    {
        $this->published();
        $before = $this->snapshot();
        $this->actingAs($this->user($role))->get('/admin/course-faqs')->assertForbidden();
        $this->get('/admin/course-faqs/'.$this->course->id)->assertForbidden();
        foreach (['draft', 'publish', 'availability'] as $action) {
            $this->post('/admin/course-faqs/'.$this->course->id.'/'.$action, ['revision' => 2, 'items' => [], 'reviewed' => true, 'available' => false, 'reason' => 'forged'])->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_stale_admin_model_cannot_write_after_account_or_role_change(): void
    {
        $this->published();
        $this->admin->forceFill(['is_active' => false])->save();
        $before = $this->snapshot();
        try {
            $this->service->save($this->admin, $this->course, 2, []);
            $this->fail('Inactive admin must fail.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->admin->forceFill(['is_active' => true])->save();
        $this->admin->roles()->detach();
        try {
            $this->service->publish($this->admin, $this->course, 2, true);
            $this->fail('Removed admin must fail.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($this->items(), $this->service->publicItems($this->course));
    }
}
