<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseReviews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CourseReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $peer;

    private User $admin;

    private User $coach;

    private Course $course;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        foreach (['student', 'peer', 'admin', 'coach'] as $key) {
            $this->{$key} = User::factory()->create();
            $this->{$key}->roles()->attach(Role::where('key', $key === 'peer' ? 'student' : $key)->value('id'));
        }
        $this->course = Course::factory()->create(['coach_id' => $this->coach->id]);
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'course_id' => $this->course->id, 'cohort_id' => Cohort::factory()->create(['course_id' => $this->course->id])->id]);
    }

    private function fields(array $changes = []): array
    {
        return [...['display_name' => 'نام انتخابی دانشجو', 'rating' => 4, 'body' => 'این متن آزمایشی نظر دوره است.'], ...$changes];
    }

    private function save(array $changes = []): CourseReview
    {
        return app(CourseReviews::class)->save($this->student, $this->course, $this->fields($changes), 0);
    }

    private function publish(?CourseReview $review = null): CourseReview
    {
        $service = app(CourseReviews::class);
        $review ??= $this->save();
        $service->submit($this->student, $review, $review->revision, true);
        $service->review($this->admin, $review->fresh(), $review->fresh()->revision, 'publish', null, true);

        return $review->fresh();
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('An invalid version or source must be refused.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    private function listing(): array
    {
        return app(CourseReviews::class)->publicListing($this->course);
    }

    private function snapshot(): array
    {
        return collect(['course_reviews', 'course_review_submissions', 'course_review_publications', 'course_review_withdrawals', 'audit_events'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
    }

    public function test_zero_state_has_no_review_or_fabricated_score(): void
    {
        $result = $this->listing();
        $this->assertSame(0, $result['review_count']);
        $this->assertNull($result['review_mean']);
        $this->assertTrue($result['reviews']->isEmpty());
        $this->assertDatabaseCount('course_reviews', 0);
    }

    public function test_private_draft_never_uses_account_name_or_publishes_any_fields(): void
    {
        $review = $this->save();
        $this->assertSame('نام انتخابی دانشجو', $review->draft['display_name']);
        $this->assertNotSame($this->student->name, $review->draft['display_name']);
        $this->assertStringNotContainsString('نام انتخابی دانشجو', $review->getRawOriginal('draft'));
        $this->assertSame(0, $this->listing()['review_count']);
        $this->assertDatabaseCount('course_review_publications', 0);
        Http::assertNothingSent();
    }

    public function test_submit_requires_explicit_consent_and_freezes_source_and_private_fields(): void
    {
        $review = $this->save();
        $service = app(CourseReviews::class);
        $this->invalid(fn () => $service->submit($this->student, $review, 1, false));
        $service->submit($this->student, $review, 1, true);
        $submission = $review->fresh()->latestSubmission;
        $this->assertSame($this->enrollment->id, $submission->enrollment_id);
        $this->assertSame($this->student->id, $submission->definition['owner_id']);
        $this->assertSame($this->course->id, $submission->definition['course_id']);
        $this->assertSame(CourseReviews::PUBLIC_CONSENT, $submission->definition['consent_text']);
        $this->assertStringNotContainsString('این متن آزمایشی', $submission->getRawOriginal('definition'));
        $this->assertSame(0, $this->listing()['review_count']);
        $this->assertDatabaseCount('course_review_submissions', 1);
    }

    public function test_only_current_admin_can_publish_with_explicit_review(): void
    {
        $review = $this->save();
        $service = app(CourseReviews::class);
        $service->submit($this->student, $review, 1, true);
        $this->invalid(fn () => $service->review($this->admin, $review->fresh(), 2, 'publish'));
        foreach ([$this->student, $this->peer, $this->coach] as $actor) {
            try {
                $service->review($actor, $review->fresh(), 2, 'publish', null, true);
                $this->fail('Non-admin publication must be forbidden.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $service->review($this->admin, $review->fresh(), 2, 'publish', null, true);
        $this->assertSame(1, $this->listing()['review_count']);
        $this->assertSame(4.0, $this->listing()['review_mean']);
        $fields = $this->listing()['reviews']->items()[0];
        $this->assertSame(['display_name', 'rating', 'body', 'published_at'], array_keys($fields));
        $this->assertSame($this->fields()['display_name'], $fields['display_name']);
    }

    public function test_publish_and_consent_round_trip_under_tehran_timezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Tehran');
        try {
            $review = $this->publish();
            $this->assertStringEndsWith('+00:00', $review->latestSubmission->definition['consented_at']);
            $this->assertSame(1, $this->listing()['review_count']);
            $this->assertTrue($review->currentPublication->consented_at->equalTo($review->latestSubmission->consented_at));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_private_edit_does_not_replace_published_version_or_old_consent(): void
    {
        $review = $this->publish();
        $publication = $review->currentPublication->getAttributes();
        app(CourseReviews::class)->save($this->student, $this->course, $this->fields(['rating' => 1, 'body' => 'این پیش‌نویس خصوصی بعدی است.']), $review->revision);
        $this->assertSame($publication, $review->currentPublication->fresh()->getAttributes());
        $fields = $this->listing()['reviews']->items()[0];
        $this->assertSame(4, $fields['rating']);
        $this->assertSame('این متن آزمایشی نظر دوره است.', $fields['body']);
    }

    public function test_saving_a_new_draft_withdraws_only_pending_submission(): void
    {
        $service = app(CourseReviews::class);
        $review = $this->save();
        $service->submit($this->student, $review, 1, true);
        $before = $review->fresh()->latestSubmission->definition;
        $service->save($this->student, $this->course, $this->fields(['rating' => 2]), 2);
        $this->assertSame('withdrawn', $review->fresh()->latestSubmission->status);
        $this->assertSame($before, $review->fresh()->latestSubmission->definition);
        $this->invalid(fn () => $service->review($this->admin, $review->fresh(), 3, 'publish', null, true));
    }

    public function test_stale_save_submit_and_publish_never_duplicate_records_or_audit(): void
    {
        $service = app(CourseReviews::class);
        $review = $this->save();
        $before = $this->snapshot();
        $this->invalid(fn () => $service->save($this->student, $this->course, $this->fields(), 0));
        $this->assertEquals($before, $this->snapshot());
        $service->submit($this->student, $review, 1, true);
        $before = $this->snapshot();
        $this->invalid(fn () => $service->submit($this->student, $review->fresh(), 1, true));
        $this->assertEquals($before, $this->snapshot());
        $service->review($this->admin, $review->fresh(), 2, 'publish', null, true);
        $before = $this->snapshot();
        $this->invalid(fn () => $service->review($this->admin, $review->fresh(), 2, 'publish', null, true));
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_owner_withdrawal_closes_publication_and_cannot_be_undone_by_old_approval(): void
    {
        $service = app(CourseReviews::class);
        $review = $this->publish();
        $original = $review->currentPublication->getAttributes();
        $service->withdraw($this->student, $review, 3);
        $this->assertSame(0, $this->listing()['review_count']);
        $this->assertSame($original, $review->currentPublication->fresh()->getAttributes());
        $this->invalid(fn () => $service->review($this->admin, $review->fresh(), 4, 'publish', null, true));
        $this->assertDatabaseCount('course_review_withdrawals', 1);
        $this->assertFalse($review->fresh()->public_enabled);
    }

    public function test_owner_keeps_withdrawal_right_after_student_role_or_enrollment_loss(): void
    {
        $review = $this->publish();
        $this->student->roles()->detach();
        $this->enrollment->update(['status' => 'cancelled']);
        app(CourseReviews::class)->withdraw($this->student, $review, 3);
        $this->assertFalse($review->fresh()->public_enabled);
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_admin_withdrawal_requires_private_reason_and_no_owner_consent_impersonation(): void
    {
        $review = $this->publish();
        $service = app(CourseReviews::class);
        $this->invalid(fn () => $service->withdraw($this->admin, $review, 3));
        $service->withdraw($this->admin, $review, 3, 'دلیل خصوصی مدیریت');
        $record = $review->withdrawals()->sole();
        $this->assertSame('دلیل خصوصی مدیریت', $record->reason);
        $this->assertStringNotContainsString('دلیل خصوصی', $record->getRawOriginal('reason'));
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_rejection_keeps_note_private_and_old_publication_unchanged(): void
    {
        $service = app(CourseReviews::class);
        $review = $this->publish();
        $service->save($this->student, $this->course, $this->fields(['rating' => 1]), 3);
        $service->submit($this->student, $review->fresh(), 4, true);
        $service->review($this->admin, $review->fresh(), 5, 'reject', 'لطفاً متن را روشن‌تر کنید.');
        $submission = $review->fresh()->latestSubmission;
        $this->assertSame('rejected', $submission->status);
        $this->assertStringNotContainsString('روشن‌تر', $submission->getRawOriginal('note'));
        $this->assertSame(4, $this->listing()['reviews']->items()[0]['rating']);
    }

    public function test_source_enrollment_cancellation_suppresses_only_its_public_snapshot(): void
    {
        $review = $this->publish();
        $this->enrollment->update(['status' => 'cancelled']);
        $this->assertSame(0, $this->listing()['review_count']);
        $this->enrollment->update(['status' => 'active']);
        $this->assertSame(1, $this->listing()['review_count']);
        $this->assertSame(1, $review->fresh()->current_version);
    }

    public function test_owner_role_verification_and_activation_are_current_public_conditions(): void
    {
        $this->publish();
        foreach (['is_active' => false, 'phone_verified_at' => null] as $field => $value) {
            $before = $this->student->getAttribute($field);
            $this->student->forceFill([$field => $value])->save();
            $this->assertSame(0, $this->listing()['review_count']);
            $this->student->forceFill([$field => $before])->save();
        }
        $this->student->roles()->detach();
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_pending_source_cancellation_is_rechecked_before_publication(): void
    {
        $review = $this->save();
        $service = app(CourseReviews::class);
        $service->submit($this->student, $review, 1, true);
        $this->enrollment->update(['status' => 'cancelled']);
        $before = $this->snapshot();
        $this->invalid(fn () => $service->review($this->admin, $review->fresh(), 2, 'publish', null, true));
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_tampered_hash_or_ciphertext_is_excluded_from_public_count_and_score(): void
    {
        $review = $this->publish();
        $publication = $review->currentPublication;
        $hash = $publication->definition_hash;
        $publication->update(['definition_hash' => str_repeat('0', 64)]);
        $this->assertSame(0, $this->listing()['review_count']);
        $publication->update(['definition_hash' => $hash]);
        DB::table('course_review_publications')->where('id', $publication->id)->update(['definition' => 'invalid-encrypted-source']);
        $this->assertSame(0, $this->listing()['review_count']);
        $this->assertNull($this->listing()['review_mean']);
    }

    public function test_future_or_wrong_current_version_publication_is_not_listed(): void
    {
        $review = $this->publish();
        $review->update(['current_version' => 99]);
        $this->assertSame(0, $this->listing()['review_count']);
        $review->update(['current_version' => 1]);
        $review->currentPublication->update(['published_at' => now()->addDay()]);
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_publication_pointing_at_another_review_source_cannot_disclose_it(): void
    {
        $review = $this->publish();
        Enrollment::factory()->create(['user_id' => $this->peer->id, 'course_id' => $this->course->id, 'cohort_id' => $this->enrollment->cohort_id]);
        $other = app(CourseReviews::class)->save($this->peer, $this->course, $this->fields(['display_name' => 'نام خصوصی هم‌کلاسی']), 0);
        $other->update(['current_publication_id' => $review->current_publication_id, 'public_enabled' => true, 'current_version' => 1]);
        $this->assertSame(1, $this->listing()['review_count']);
        $this->assertSame('نام انتخابی دانشجو', $this->listing()['reviews']->items()[0]['display_name']);
    }

    public function test_malformed_rating_even_with_matching_hash_is_refused(): void
    {
        $review = $this->publish();
        $submission = $review->latestSubmission;
        $publication = $review->currentPublication;
        $definition = [...$submission->definition, 'rating' => 6];
        $hash = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $submission->update(['definition' => $definition, 'definition_hash' => $hash]);
        $publication->update(['definition' => $definition, 'definition_hash' => $hash]);
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_draft_rating_name_and_body_are_normalized_and_validated(): void
    {
        foreach ([['rating' => 0], ['rating' => 6], ['rating' => 1.5], ['display_name' => "نام\nدوخطی"], ['body' => '  '], ['display_name' => ' ']] as $change) {
            $this->invalid(fn () => $this->save($change));
        }
        $review = $this->save(['display_name' => '  0  ', 'rating' => '5']);
        $this->assertSame('0', $review->draft['display_name']);
        $this->assertSame(5, $review->draft['rating']);
    }

    public function test_course_review_workflow_does_not_change_money_learning_or_credentials(): void
    {
        $snapshot = fn () => collect(['payments', 'refunds', 'enrollments', 'lesson_progress', 'learning_reward_events', 'certificate_requests', 'course_certificates'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
        $before = $snapshot();
        $review = $this->publish();
        app(CourseReviews::class)->withdraw($this->student, $review, 3);
        $this->assertEquals($before, $snapshot());
        $this->assertSame(1, AuditEvent::where('action', 'course_review.published')->count());
    }

    public function test_draft_creation_requires_current_student_and_own_active_enrollment(): void
    {
        $before = $this->snapshot();
        foreach ([$this->peer, $this->coach, $this->admin] as $actor) {
            try {
                app(CourseReviews::class)->save($actor, $this->course, $this->fields(), 0);
                $this->fail('Only an eligible enrolled student can create a review.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_rating_mean_and_pagination_count_only_current_valid_public_snapshots(): void
    {
        $this->publish();
        $service = app(CourseReviews::class);
        for ($index = 0; $index < 12; $index++) {
            $student = User::factory()->create();
            $student->roles()->attach(Role::where('key', 'student')->value('id'));
            Enrollment::factory()->create(['user_id' => $student->id, 'course_id' => $this->course->id, 'cohort_id' => $this->enrollment->cohort_id]);
            $review = $service->save($student, $this->course, $this->fields(['display_name' => 'شرکت‌کننده آزمایشی '.$index, 'rating' => 2]), 0);
            $service->submit($student, $review, 1, true);
            $service->review($this->admin, $review->fresh(), 2, 'publish', null, true);
        }
        $first = $this->listing();
        $second = $service->publicListing($this->course, 2);
        $this->assertSame(13, $first['review_count']);
        $this->assertSame(2.2, $first['review_mean']);
        $this->assertCount(12, $first['reviews']->items());
        $this->assertCount(1, $second['reviews']->items());
        $this->assertSame(13, $second['review_count']);
        $this->assertSame(2.2, $second['review_mean']);
        $this->assertStringContainsString('reviews_page=2', $first['reviews']->nextPageUrl());
    }

    public function test_public_display_name_is_frozen_and_unrelated_to_later_account_name_changes(): void
    {
        $this->publish();
        $this->student->update(['name' => 'نام خصوصی تازه حساب']);
        $this->assertSame('نام انتخابی دانشجو', $this->listing()['reviews']->items()[0]['display_name']);
    }

    public function test_rebinding_submission_to_another_students_enrollment_is_not_public(): void
    {
        $review = $this->publish();
        $peerEnrollment = Enrollment::factory()->create(['user_id' => $this->peer->id, 'course_id' => $this->course->id, 'cohort_id' => $this->enrollment->cohort_id]);
        $review->latestSubmission->update(['enrollment_id' => $peerEnrollment->id]);
        $this->assertSame(0, $this->listing()['review_count']);
        $this->assertNull($this->listing()['review_mean']);
    }

    public function test_changed_consent_text_with_matching_hash_is_still_invalid(): void
    {
        $review = $this->publish();
        $definition = [...$review->latestSubmission->definition, 'consent_text' => 'رضایت دیگری که صاحب نظر نداده است'];
        $hash = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $review->latestSubmission->update(['definition' => $definition, 'definition_hash' => $hash]);
        $review->currentPublication->update(['definition' => $definition, 'definition_hash' => $hash]);
        $this->assertSame(0, $this->listing()['review_count']);
    }

    public function test_http_owner_index_and_editor_have_zero_state_without_auto_name_or_rating(): void
    {
        $this->actingAs($this->student)->get('/course-reviews')->assertInertia(fn (Assert $page) => $page->has('courses.data', 1)->where('courses.data.0.id', $this->course->id));
        $this->get('/course-reviews/'.$this->course->id)->assertInertia(fn (Assert $page) => $page->where('review', null)->where('history', null)->where('can_edit', true));
        $this->assertDatabaseCount('course_reviews', 0);
    }

    public function test_http_save_ignores_client_owner_course_and_publication_fields(): void
    {
        $this->actingAs($this->student)->post('/course-reviews/'.$this->course->id, ['revision' => 0, 'definition' => [...$this->fields(), 'owner_id' => $this->peer->id, 'public_enabled' => true], 'user_id' => $this->admin->id, 'course_id' => 999999, 'current_version' => 10])->assertSessionHasNoErrors();
        $review = CourseReview::sole();
        $this->assertSame($this->student->id, $review->user_id);
        $this->assertSame($this->course->id, $review->course_id);
        $this->assertFalse($review->public_enabled);
        $this->assertSame(0, $review->current_version);
        $this->assertSame(['display_name', 'rating', 'body'], array_keys($review->draft));
    }

    public function test_http_peers_cannot_read_another_students_private_draft(): void
    {
        $this->save(['body' => 'پیش‌نویس خصوصی ویژه صاحب نظر۹۹']);
        $this->actingAs($this->peer)->get('/course-reviews/'.$this->course->id)->assertForbidden();
        Enrollment::factory()->create(['user_id' => $this->peer->id, 'course_id' => $this->course->id, 'cohort_id' => $this->enrollment->cohort_id]);
        $this->get('/course-reviews/'.$this->course->id)->assertInertia(fn (Assert $page) => $page->where('review', null)->where('history', null))->assertDontSee('پیش‌نویس خصوصی ویژه صاحب نظر۹۹');
        $this->post('/course-reviews/'.$this->course->id.'/submit', ['revision' => 1, 'public_consent' => true])->assertNotFound();
    }

    public function test_http_admin_routes_are_forbidden_to_other_panels_for_both_read_and_write(): void
    {
        $review = $this->save();
        $organization = User::factory()->create();
        $organization->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        foreach ([$this->student, $this->peer, $this->coach, $organization] as $actor) {
            $this->actingAs($actor)->get('/admin/course-reviews')->assertForbidden();
            $this->get('/admin/course-reviews/'.$review->id)->assertForbidden();
            $this->post('/admin/course-reviews/'.$review->id.'/review', ['revision' => 1, 'action' => 'publish', 'reviewed' => true])->assertForbidden();
            $this->post('/admin/course-reviews/'.$review->id.'/withdraw', ['revision' => 1, 'reason' => 'غیرمجاز'])->assertForbidden();
        }
        $this->assertDatabaseCount('course_review_publications', 0);
    }

    public function test_http_explicit_consent_review_and_public_minimal_projection(): void
    {
        $review = $this->save(['display_name' => '<img src=x onerror=window.reviewXss=1> نام انتخابی', 'body' => '<script>privatePlainText99</script> متن نظر']);
        $this->student->update(['name' => 'نام واقعی خصوصی حساب۹۹']);
        $ownerUrl = '/course-reviews/'.$this->course->id;
        $this->actingAs($this->student)->from($ownerUrl)->post($ownerUrl.'/submit', ['revision' => 1])->assertSessionHasErrors('public_consent');
        $this->post($ownerUrl.'/submit', ['revision' => 1, 'public_consent' => true])->assertSessionHasNoErrors();
        $adminUrl = '/admin/course-reviews/'.$review->id;
        $this->actingAs($this->admin)->get($adminUrl)->assertInertia(fn (Assert $page) => $page->where('selected.id', $review->id)->where('selected.submission.status', 'pending')->where('selected.submission.source_active', true)->missing('selected.submission.definition.owner_id'));
        $this->from($adminUrl)->post($adminUrl.'/review', ['revision' => 2, 'action' => 'publish'])->assertSessionHasErrors('reviewed');
        $this->post($adminUrl.'/review', ['revision' => 2, 'action' => 'publish', 'reviewed' => true])->assertSessionHasNoErrors();
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertSee('data-public-course-review', false)->assertSee('&lt;img', false)->assertSee('&lt;script&gt;', false)->assertDontSee('<script>privatePlainText99', false)->assertDontSee('نام واقعی خصوصی حساب۹۹')->assertDontSee('"owner_id"', false)->assertDontSee('"enrollment_id"', false);
    }

    public function test_http_role_loss_keeps_owner_history_and_withdrawal_control(): void
    {
        $review = $this->publish();
        $this->student->roles()->detach();
        $this->actingAs($this->student)->get('/course-reviews/'.$this->course->id)->assertInertia(fn (Assert $page) => $page->where('can_edit', false)->where('review.id', $review->id)->has('history.publications.data', 1));
        $this->post('/course-reviews/'.$this->course->id.'/withdraw', ['revision' => 3])->assertSessionHasNoErrors();
        $this->assertFalse($review->fresh()->public_enabled);
        $this->get('/course-reviews')->assertInertia(fn (Assert $page) => $page->has('courses.data', 1));
    }

    public function test_http_public_course_does_not_show_a_draft_or_pending_review_or_score(): void
    {
        $review = $this->save(['body' => 'متن خصوصی هنوز تأیید نشده۹۹']);
        $url = '/catalog/'.$this->course->slug;
        $this->get($url)->assertOk()->assertSee('data-public-reviews-empty', false)->assertDontSee('data-public-review-summary', false)->assertDontSee('متن خصوصی هنوز تأیید نشده۹۹');
        app(CourseReviews::class)->submit($this->student, $review, 1, true);
        $this->get($url)->assertOk()->assertDontSee('متن خصوصی هنوز تأیید نشده۹۹')->assertDontSee('data-public-review-summary', false);
    }

    public function test_http_bad_review_pagination_is_refused_and_course_visibility_still_applies(): void
    {
        $this->publish();
        $this->get('/catalog/'.$this->course->slug.'?reviews_page=0')->assertSessionHasErrors('reviews_page');
        $this->get('/catalog/'.$this->course->slug.'?reviews_page=1000001')->assertSessionHasErrors('reviews_page');
        $this->get('/catalog/'.$this->course->slug.'?reviews_page=2')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->course->update(['is_published' => false]);
        $this->get('/catalog/'.$this->course->slug)->assertNotFound();
    }

    public function test_http_removed_admin_cannot_reuse_a_loaded_moderation_form(): void
    {
        $review = $this->save();
        app(CourseReviews::class)->submit($this->student, $review, 1, true);
        $this->actingAs($this->admin)->get('/admin/course-reviews/'.$review->id)->assertOk();
        $this->admin->roles()->detach();
        $this->post('/admin/course-reviews/'.$review->id.'/review', ['revision' => 2, 'action' => 'publish', 'reviewed' => true])->assertForbidden();
        $this->assertDatabaseCount('course_review_publications', 0);
    }

    public function test_migration_refuses_to_discard_drafts_consent_and_history(): void
    {
        $this->save();
        $migration = require database_path('migrations/2026_11_29_234019_create_course_review_workflow_tables.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
