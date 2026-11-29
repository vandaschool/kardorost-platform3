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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NestedDiscussionReplyTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $coach;

    private User $admin;

    private Cohort $cohort;

    private CourseDiscussion $discussion;

    private DiscussionPost $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        foreach (['student', 'coach', 'admin'] as $role) {
            $this->{$role} = User::factory()->create();
            $this->{$role}->roles()->attach(Role::where('key', $role)->value('id'));
        }
        $this->cohort = Cohort::factory()->create(['course_id' => Course::factory()->create(['coach_id' => $this->coach->id])->id]);
        Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $this->cohort->id]);
        $this->discussion = app(CourseDiscussions::class)->create($this->student, $this->cohort, ['title' => 'پرسش مستقل آزمایشی', 'body' => 'متن مرجع خصوصی کلاس', 'kind' => 'question', 'request_key' => (string) Str::uuid()]);
        $this->root = $this->discussion->posts()->sole();
    }

    private function reply(?DiscussionPost $parent = null, ?string $key = null): DiscussionPost
    {
        return app(CourseDiscussions::class)->reply($this->coach, $this->discussion, 'پاسخ آزمایشی مستقل', $key ?? (string) Str::uuid(), $parent?->id);
    }

    private function url(): string
    {
        return '/discussions/'.$this->discussion->id.'/posts';
    }

    private function counts(): array
    {
        return [DiscussionPost::count(), DB::table('discussion_post_revisions')->count(), AuditEvent::count(), DB::table('notifications')->count()];
    }

    public function test_reply_reference_and_revision_are_saved_with_generic_audit_and_no_outbound_request(): void
    {
        $post = $this->reply($this->root);
        $this->assertSame($this->root->id, $post->parent_post_id);
        $this->assertSame($this->root->id, $post->revisions()->sole()->parent_post_id);
        $this->assertSame($this->root->id, AuditEvent::where('action', 'discussion.replied')->sole()->metadata['parent_post_id']);
        $this->assertSame($this->root->id, $post->parentPost->id);
        $this->assertSame(1, $post->revision);
        $this->assertSame('متن مرجع خصوصی کلاس', $this->root->fresh()->body);
        foreach (DB::table('notifications')->pluck('data') as $data) {
            $this->assertStringNotContainsString('متن مرجع خصوصی کلاس', $data);
        }
        Http::assertNothingSent();
    }

    public function test_a_reply_can_target_a_previous_reply_without_rewriting_either_ancestor(): void
    {
        $first = $this->reply($this->root);
        $second = $this->reply($first);
        $this->assertSame($first->id, $second->parent_post_id);
        $this->assertSame($this->root->id, $first->fresh()->parent_post_id);
        $this->assertNull($this->root->fresh()->parent_post_id);
        $this->actingAs($this->student)->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->where('posts.data.2.parent.id', $first->id)->where('posts.data.2.parent.body', $first->body));
    }

    public function test_old_flat_reply_payload_omitting_the_reference_still_works(): void
    {
        $this->actingAs($this->coach)->post($this->url(), ['body' => 'پاسخ بدون مرجع', 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $post = DiscussionPost::latest('id')->firstOrFail();
        $this->assertNull($post->parent_post_id);
        $this->assertNull($post->revisions()->sole()->parent_post_id);
    }

    public function test_same_uuid_with_different_parent_or_no_parent_cannot_create_or_reparent(): void
    {
        $key = (string) Str::uuid();
        $post = $this->reply($this->root, $key);
        $counts = $this->counts();
        foreach ([null, $post->id] as $parentId) {
            $this->actingAs($this->coach)->post($this->url(), ['body' => $post->body, 'request_key' => $key, 'parent_post_id' => $parentId])->assertSessionHasErrors('discussion');
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($this->root->id, $post->fresh()->parent_post_id);
    }

    public function test_exact_retry_after_parent_is_hidden_remains_idempotent_and_new_reply_is_refused(): void
    {
        $key = (string) Str::uuid();
        $post = $this->reply($this->root, $key);
        app(CourseDiscussions::class)->moderatePost($this->admin, $this->root, 1, true, 'نیازمند رسیدگی');
        $before = $this->counts();
        $data = ['body' => $post->body, 'request_key' => strtoupper($key), 'parent_post_id' => $this->root->id];
        $this->actingAs($this->coach)->post($this->url(), $data)->assertSessionHasNoErrors();
        $this->post($this->url(), [...$data, 'request_key' => (string) Str::uuid()])->assertSessionHasErrors('discussion');
        $this->assertSame($before, $this->counts());
    }

    public function test_target_must_exist_be_visible_and_belong_to_the_same_discussion(): void
    {
        $other = CourseDiscussion::factory()->create();
        $foreign = DiscussionPost::factory()->create(['course_discussion_id' => $other->id]);
        app(CourseDiscussions::class)->moderatePost($this->admin, $this->root, 1, true, 'نیازمند رسیدگی');
        $before = $this->counts();
        foreach ([$foreign->id, $this->root->id, 999999] as $parentId) {
            $this->actingAs($this->coach)->post($this->url(), ['body' => 'پاسخ تازه', 'request_key' => (string) Str::uuid(), 'parent_post_id' => $parentId])->assertSessionHasErrors('discussion');
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_reference_identifiers_are_validated_without_an_existence_oracle(): void
    {
        foreach ([0, -1, 'not-an-id', ['id' => 1], 1.5] as $value) {
            $this->actingAs($this->coach)->post($this->url(), ['body' => 'پاسخ تازه', 'request_key' => (string) Str::uuid(), 'parent_post_id' => $value])->assertSessionHasErrors('parent_post_id');
        }
        $this->assertDatabaseCount('discussion_posts', 1);
    }

    public function test_hidden_parent_exposes_only_placeholder_in_child_context_even_to_staff(): void
    {
        $this->reply($this->root);
        app(CourseDiscussions::class)->moderatePost($this->admin, $this->root, 1, true, 'دلیل خصوصی مدیریت');
        foreach ([$this->student, $this->coach, $this->admin] as $actor) {
            $response = $this->actingAs($actor)->get('/discussions/'.$this->discussion->id);
            $response->assertInertia(fn (Assert $page) => $page->where('posts.data.1.parent', ['unavailable' => true]));
            if ($actor->id === $this->student->id) {
                $response->assertDontSee('متن مرجع خصوصی کلاس')->assertDontSee('دلیل خصوصی مدیریت');
            }
        }
    }

    public function test_parent_edit_and_unhide_follow_current_visibility_without_rewriting_child(): void
    {
        $child = $this->reply($this->root);
        $attributes = $child->fresh()->getAttributes();
        $history = $child->revisions()->get()->map->getAttributes()->all();
        $service = app(CourseDiscussions::class);
        $service->edit($this->student, $this->root, 1, 'متن تازه مرجع');
        $this->actingAs($this->coach)->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->where('posts.data.1.parent.body', 'متن تازه مرجع'));
        $service->moderatePost($this->admin, $this->root->fresh(), 2, true, 'نیازمند رسیدگی');
        $service->moderatePost($this->admin, $this->root->fresh(), 3, false, 'رسیدگی انجام شد');
        $this->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->where('posts.data.1.parent.body', 'متن تازه مرجع'));
        $this->assertSame($attributes, $child->fresh()->getAttributes());
        $this->assertSame($history, $child->revisions()->get()->map->getAttributes()->all());
    }

    public function test_hidden_child_does_not_expose_its_reference_to_members(): void
    {
        $child = $this->reply($this->root);
        app(CourseDiscussions::class)->moderatePost($this->admin, $child, 1, true, 'رسیدگی خصوصی');
        $this->actingAs($this->student)->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->missing('posts.data.1.parent')->where('posts.data.1.body', null)->where('posts.data.1.author_name', null));
    }

    public function test_edit_cannot_reparent_and_every_new_revision_keeps_original_reference(): void
    {
        $child = $this->reply($this->root);
        $this->actingAs($this->coach)->patch('/discussions/'.$this->discussion->id.'/posts/'.$child->id, ['revision' => 1, 'body' => 'ویرایش پیام فرزند', 'parent_post_id' => null])->assertSessionHasNoErrors();
        $this->assertSame($this->root->id, $child->fresh()->parent_post_id);
        $this->assertSame([$this->root->id, $this->root->id], $child->revisions()->orderBy('revision')->pluck('parent_post_id')->all());
    }

    public function test_parent_outside_current_page_has_authorized_locate_link(): void
    {
        for ($i = 0; $i < 19; $i++) {
            DiscussionPost::factory()->create(['course_discussion_id' => $this->discussion->id]);
        }
        $child = $this->reply($this->root);
        $this->actingAs($this->student)->get('/discussions/'.$this->discussion->id.'?page=2')->assertInertia(fn (Assert $page) => $page->has('posts.data', 1)->where('posts.data.0.id', $child->id)->where('posts.data.0.parent.id', $this->root->id)->where('posts.data.0.parent.url', '/discussions/'.$this->discussion->id.'/posts/'.$this->root->id.'/locate')->missing('posts.data.0.parent.email')->missing('posts.data.0.parent.phone'));
        $this->get('/discussions/'.$this->discussion->id.'/posts/'.$this->root->id.'/locate')->assertRedirect('/discussions/'.$this->discussion->id.'?page=1#post-'.$this->root->id);
    }

    public function test_current_membership_and_coach_assignment_are_rechecked_for_targeted_reply(): void
    {
        Enrollment::where('user_id', $this->student->id)->update(['status' => 'cancelled']);
        $this->actingAs($this->student)->post($this->url(), ['body' => 'پس از قطع دسترسی', 'request_key' => (string) Str::uuid(), 'parent_post_id' => $this->root->id])->assertForbidden();
        $this->cohort->course->update(['coach_id' => $this->admin->id]);
        $this->actingAs($this->coach)->post($this->url(), ['body' => 'مدرس سابق', 'request_key' => (string) Str::uuid(), 'parent_post_id' => $this->root->id])->assertForbidden();
        $this->assertDatabaseCount('discussion_posts', 1);
    }

    public function test_corrupt_cross_discussion_or_forward_reference_never_discloses_parent_fields(): void
    {
        $child = $this->reply($this->root);
        $other = CourseDiscussion::factory()->create();
        $foreign = DiscussionPost::factory()->create(['course_discussion_id' => $other->id, 'body' => 'متن خصوصی گفت‌وگوی دیگر']);
        $forward = $this->reply();
        foreach ([$foreign->id, $forward->id, $child->id] as $parentId) {
            DB::table('discussion_posts')->where('id', $child->id)->update(['parent_post_id' => $parentId]);
            $this->actingAs($this->student)->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->where('posts.data.1.parent', ['unavailable' => true]))->assertDontSee('متن خصوصی گفت‌وگوی دیگر');
        }
    }

    public function test_targeted_reply_does_not_change_payments_enrollment_progress_rewards_or_certificates(): void
    {
        $snapshot = fn () => collect(['payments', 'refunds', 'enrollments', 'lesson_progress', 'learning_reward_events', 'certificate_requests', 'course_certificates'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
        $before = $snapshot();
        $this->reply($this->root);
        $this->assertEquals($before, $snapshot());
    }

    public function test_parent_preview_has_bounded_text_and_no_private_account_fields(): void
    {
        app(CourseDiscussions::class)->edit($this->student, $this->root, 1, str_repeat('الف', 500));
        $this->reply($this->root);
        $this->actingAs($this->student)->get('/discussions/'.$this->discussion->id)->assertInertia(fn (Assert $page) => $page->where('posts.data.1.parent.body', str_repeat('الف', 60).'...')->missing('posts.data.1.parent.author_id')->missing('posts.data.1.parent.request_key')->missing('posts.data.1.parent.email'));
    }

    public function test_selected_nested_answer_still_follows_existing_acceptance_rules(): void
    {
        $child = $this->reply($this->root);
        app(CourseDiscussions::class)->accept($this->student, $this->discussion, 1, $child->id);
        $this->assertSame($child->id, $this->discussion->fresh()->accepted_post_id);
        app(CourseDiscussions::class)->edit($this->coach, $child, 1, 'تغییر پاسخ منتخب');
        $this->assertNull($this->discussion->fresh()->accepted_post_id);
    }

    public function test_migration_refuses_to_discard_existing_nested_history(): void
    {
        $this->reply($this->root);
        $migration = require database_path('migrations/2026_11_29_231704_add_parent_post_to_discussion_posts.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_parent_deletion_is_restricted_while_children_reference_it(): void
    {
        $this->reply($this->root);
        $this->expectException(QueryException::class);
        $this->root->delete();
    }
}
