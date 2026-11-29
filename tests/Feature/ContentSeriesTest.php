<?php

namespace Tests\Feature;

use App\Models\ContentPage;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentPublishing;
use App\Services\ContentRedirects;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentSeriesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['name' => 'نام خصوصی حساب مجموعه']);
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function definition(array $extra = []): array
    {
        return [...['title' => 'عنوان عمومی مجموعه', 'excerpt' => 'خلاصه عمومی مجموعه', 'body' => 'معرفی عمومی مجموعه', 'meta_description' => ''], ...$extra];
    }

    private function page(string $kind, string $slug, array $extra = [], bool $publish = true): ContentPage
    {
        $service = app(ContentPublishing::class);
        $page = $service->create($this->admin, $kind, $slug, $this->definition($extra));
        if ($publish) {
            $service->publish($this->admin, $page, 1);
        }

        return $page->fresh();
    }

    private function articles(): array
    {
        return [$this->page('article', 'series-alpha95', ['title' => 'مقالهٔ الف', 'byline' => 'نام صریح الف']), $this->page('article', 'series-beta95', ['title' => 'مقالهٔ ب'])];
    }

    private function series(array $slugs, string $slug = 'ordered-series95', array $extra = [], bool $publish = true): ContentPage
    {
        return $this->page('series', $slug, ['article_slugs' => $slugs, ...$extra], $publish);
    }

    private function snapshot(): array
    {
        $all = [];
        foreach (['content_pages', 'content_publications', 'content_schedules', 'content_redirects', 'audit_events', 'lesson_progress', 'learning_reward_events', 'certificate_requests', 'course_certificates', 'payments', 'enrollments'] as $table) {
            $all[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $all;
    }

    public function test_zero_data_catalogue_does_not_generate_series_progress_rewards_or_credentials(): void
    {
        $before = $this->snapshot();
        $this->get('/series')->assertOk()->assertSee('هنوز مجموعه‌ای')->assertDontSee($this->admin->name)->assertDontSee($this->admin->email);
        $this->get('/series/missing-series')->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('content_pages', 0);
    }

    public function test_empty_optional_metadata_keeps_legacy_article_definition_and_hash_exact(): void
    {
        $service = app(ContentPublishing::class);
        $old = $service->definition($this->definition(['tags' => ['مسیر'], 'category' => 'حرفه', 'byline' => 'نام صریح']));
        foreach ([null, []] as $value) {
            $same = $service->definition([...$old, 'article_slugs' => $value]);
            $this->assertSame($old, $same);
            $this->assertSame($service->hash($old), $service->hash($same));
        }
        $article = $this->page('article', 'legacy-series-free', $old);
        $this->get($article->publicPath())->assertOk()->assertSee('نام صریح');
        $this->assertArrayNotHasKey('article_slugs', $article->draft);
    }

    public static function invalidLists(): array
    {
        return [[0], [false], [''], [['slug' => 'series-alpha95']], [[null]], [[1]], [['same-slug', 'same-slug']], [['../private']], [['https://example.test/a']], [['UPPER']], [['ab']], [[str_repeat('a', 81)]], [["bad\nslug"]], [['نام']], [array_fill(0, 41, 'same-slug')]];
    }

    #[DataProvider('invalidLists')]
    public function test_invalid_ordered_references_are_rejected_without_draft_history_or_audit_changes(mixed $input): void
    {
        $page = $this->series([], publish: false);
        $before = $this->snapshot();
        $this->actingAs($this->admin)->patchJson('/admin/content/'.$page->id.'/draft', ['revision' => $page->revision, 'definition' => $this->definition(['article_slugs' => $input])])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_only_existing_articles_may_be_referenced_and_private_drafts_cannot_be_published(): void
    {
        $private = $this->page('article', 'private-article95', ['title' => 'عنوان محرمانه مقاله'], false);
        $series = $this->series([$private->slug], publish: false);
        $before = $this->snapshot();
        foreach ([fn () => app(ContentPublishing::class)->publish($this->admin, $series, $series->revision), fn () => app(ContentPublishing::class)->schedule($this->admin, $series, $series->revision, CarbonImmutable::now()->addHour(), true)] as $action) {
            try {
                $action();
                $this->fail('Private article reference published.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('article_slugs', $error->errors());
            }
            $this->assertSame($before, $this->snapshot());
        }
        $this->get('/series')->assertDontSee('عنوان محرمانه مقاله');
        $this->get($series->publicPath())->assertNotFound();
        $this->actingAs($this->admin)->patchJson('/admin/content/'.$series->id.'/draft', ['revision' => $series->revision, 'definition' => $this->definition(['article_slugs' => ['missing-article95']])])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_empty_series_is_a_private_draft_until_a_public_article_is_selected(): void
    {
        $series = $this->series([], publish: false);
        $before = $this->snapshot();
        $this->actingAs($this->admin)->postJson('/admin/content/'.$series->id.'/publish', ['revision' => $series->revision])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->assertSame($before, $this->snapshot());
        $this->get($series->publicPath())->assertNotFound();
    }

    public function test_order_and_introduction_are_frozen_and_republication_preserves_articles_and_old_series_version(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$beta->slug, $alpha->slug]);
        $first = $series->currentPublication->getAttributes();
        $articleVersions = [$alpha->currentPublication->getAttributes(), $beta->currentPublication->getAttributes()];
        $this->get($series->publicPath())->assertOk()->assertSeeInOrder(['مقالهٔ ب', 'مقالهٔ الف'])->assertSee('نام صریح الف')->assertDontSee($this->admin->name);
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $series, $series->revision, $this->definition(['title' => 'مقدمه خصوصی بعدی', 'article_slugs' => [$alpha->slug, $beta->slug]]));
        $service->draft($this->admin, $alpha, $alpha->revision, [...$alpha->draft, 'title' => 'عنوان خصوصی جدید الف']);
        $this->get($series->publicPath())->assertSeeInOrder(['مقالهٔ ب', 'مقالهٔ الف'])->assertDontSee('مقدمه خصوصی بعدی')->assertDontSee('عنوان خصوصی جدید الف');
        $series->refresh();
        $service->publish($this->admin, $series, $series->revision);
        $this->get($series->publicPath())->assertSee('مقدمه خصوصی بعدی')->assertSeeInOrder(['مقالهٔ الف', 'مقالهٔ ب'])->assertDontSee('عنوان خصوصی جدید الف');
        $this->assertSame($first, $series->publications()->where('number', 1)->sole()->getAttributes());
        $this->assertSame($articleVersions, [$alpha->currentPublication->fresh()->getAttributes(), $beta->currentPublication->fresh()->getAttributes()]);
        $this->assertDatabaseCount('lesson_progress', 0);
        $this->assertDatabaseCount('learning_reward_events', 0);
        $this->assertDatabaseCount('course_certificates', 0);
    }

    public function test_withdrawal_hides_article_fields_retains_positions_and_returns_link_on_reactivation_without_series_republication(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$alpha->slug, $beta->slug]);
        $original = $series->getAttributes();
        $publication = $series->currentPublication->getAttributes();
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $alpha, $alpha->revision, [...$alpha->draft, 'title' => 'عنوان محرمانه پس از بستن']);
        $alpha->refresh();
        $service->availability($this->admin, $alpha, $alpha->revision, false);
        $before = $this->snapshot();
        $this->get($series->publicPath())->assertOk()->assertSee('data-series-unavailable', false)->assertSee('مقالهٔ ب')->assertDontSee('مقالهٔ الف')->assertDontSee('نام صریح الف')->assertDontSee($alpha->publicPath(), false)->assertDontSee('عنوان محرمانه پس از بستن')->assertViewHas('items', fn ($items) => array_column($items, 'position') === [1, 2] && $items[0]['article'] === null);
        $this->assertSame($before, $this->snapshot());
        $alpha->refresh();
        $service->availability($this->admin, $alpha, $alpha->revision, true);
        $this->get($series->publicPath())->assertOk()->assertSee('مقالهٔ الف')->assertDontSee('data-series-unavailable', false)->assertDontSee('عنوان محرمانه پس از بستن');
        $this->assertSame($original, $series->fresh()->getAttributes());
        $this->assertSame($publication, $series->currentPublication->fresh()->getAttributes());
    }

    public function test_article_republication_updates_current_title_without_changing_frozen_series_order_or_history(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$beta->slug, $alpha->slug]);
        $seriesRow = $series->getAttributes();
        $seriesVersion = $series->currentPublication->getAttributes();
        $articleVersion = $alpha->currentPublication->getAttributes();
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $alpha, $alpha->revision, [...$alpha->draft, 'title' => 'عنوان تازه منتشرشده الف']);
        $this->get($series->publicPath())->assertSeeInOrder(['مقالهٔ ب', 'مقالهٔ الف'])->assertDontSee('عنوان تازه منتشرشده الف');
        $alpha->refresh();
        $service->publish($this->admin, $alpha, $alpha->revision);
        $this->get($series->publicPath())->assertSeeInOrder(['مقالهٔ ب', 'عنوان تازه منتشرشده الف'])->assertDontSee('مقالهٔ الف');
        $this->assertSame($seriesRow, $series->fresh()->getAttributes());
        $this->assertSame($seriesVersion, $series->currentPublication->fresh()->getAttributes());
        $this->assertSame($articleVersion, $alpha->publications()->where('number', 1)->sole()->getAttributes());
    }

    public function test_series_cannot_be_reactivated_while_any_referenced_article_is_hidden(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$alpha->slug, $beta->slug]);
        $service = app(ContentPublishing::class);
        $service->availability($this->admin, $series, $series->revision, false);
        $service->availability($this->admin, $beta, $beta->revision, false);
        $series->refresh();
        $before = $this->snapshot();
        $this->actingAs($this->admin)->postJson('/admin/content/'.$series->id.'/availability', ['revision' => $series->revision, 'available' => true])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_nonseries_metadata_and_nested_series_are_refused_while_same_slug_in_different_kinds_is_unambiguous(): void
    {
        [$alpha] = $this->articles();
        $series = $this->series([$alpha->slug], slug: $alpha->slug);
        $this->get('/journal/'.$alpha->slug)->assertSee('مقالهٔ الف');
        $this->get($series->publicPath())->assertOk()->assertSee('عنوان عمومی مجموعه');
        $this->assertSame('/series/'.$alpha->slug, $series->publicPath());
        foreach (['article', 'page', 'author'] as $kind) {
            $before = $this->snapshot();
            $this->actingAs($this->admin)->postJson('/admin/content', ['kind' => $kind, 'slug' => 'invalid-series-chain', 'definition' => $this->definition(['article_slugs' => [$alpha->slug]])])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
            $this->assertSame($before, $this->snapshot());
        }
        $other = $this->series([$alpha->slug], 'nested-series95');
        $before = $this->snapshot();
        $this->actingAs($this->admin)->patchJson('/admin/content/'.$series->id.'/draft', ['revision' => $series->revision, 'definition' => $this->definition(['article_slugs' => [$other->slug]])])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->postJson('/admin/content/'.$series->id.'/redirects', ['from_slug' => 'old-series95'])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_forty_unique_references_and_numeric_slug_are_supported_without_reordering(): void
    {
        $slugs = [];
        for ($i = 0; $i < 40; $i++) {
            $slug = $i === 0 ? '000' : 'bounded-article-'.$i;
            $this->page('article', $slug, ['title' => 'عنوان '.$i]);
            $slugs[] = $slug;
        }
        $wanted = array_reverse($slugs);
        $series = $this->series($wanted);
        $this->assertSame($wanted, $series->currentPublication->definition['article_slugs']);
        $this->get($series->publicPath())->assertOk()->assertViewHas('items', fn ($items) => count($items) === 40 && array_map(fn ($item) => $item['article']->slug, $items) === $wanted);
    }

    public function test_due_schedule_publishes_reviewed_order_and_cancelled_schedule_preserves_private_snapshot_history(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$alpha->slug, $beta->slug]);
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $series, $series->revision, $this->definition(['article_slugs' => [$beta->slug, $alpha->slug]]));
        $series->refresh();
        $at = CarbonImmutable::now()->addHour();
        $schedule = $service->schedule($this->admin, $series, $series->revision, $at, true);
        $this->get($series->publicPath())->assertSeeInOrder(['مقالهٔ الف', 'مقالهٔ ب']);
        $this->travelTo($at->addMinute());
        $this->assertSame('published', $service->processSchedule($schedule));
        $this->get($series->publicPath())->assertSeeInOrder(['مقالهٔ ب', 'مقالهٔ الف']);
        $series->refresh();
        $service->draft($this->admin, $series, $series->revision, $this->definition(['article_slugs' => [$alpha->slug]]));
        $series->refresh();
        $next = $service->schedule($this->admin, $series, $series->revision, CarbonImmutable::now()->addHour(), true);
        $frozen = $next->definition;
        $series->refresh();
        $service->draft($this->admin, $series, $series->revision, $this->definition(['title' => 'مجموعه خصوصی پایانی', 'article_slugs' => [$beta->slug]]));
        $this->assertSame('cancelled', $next->fresh()->status);
        $this->assertSame($frozen, $next->fresh()->definition);
        $this->actingAs($this->admin)->get('/admin/content/'.$series->id)->assertInertia(fn (Assert $view) => $view->where('page.draft.article_slugs', [$beta->slug])->where('schedules.data.0.definition.article_slugs', [$alpha->slug])->where('publications.data.0.definition.article_slugs', [$beta->slug, $alpha->slug]));
        $this->travelBack();
    }

    public function test_due_schedule_blocks_hidden_article_and_keeps_original_series_version(): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$alpha->slug]);
        $original = $series->currentPublication->getAttributes();
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $series, $series->revision, $this->definition(['article_slugs' => [$beta->slug, $alpha->slug]]));
        $series->refresh();
        $at = CarbonImmutable::now()->addHour();
        $schedule = $service->schedule($this->admin, $series, $series->revision, $at, true);
        $service->availability($this->admin, $beta, $beta->revision, false);
        $this->travelTo($at->addMinute());
        $this->assertSame('blocked', $service->processSchedule($schedule));
        $this->assertSame('invalid_content', $schedule->fresh()->reason);
        $this->assertSame([$beta->slug, $alpha->slug], $schedule->fresh()->definition['article_slugs']);
        $this->assertSame($original, $series->currentPublication->fresh()->getAttributes());
        $this->travelBack();
    }

    public static function unavailableArticleSources(): array
    {
        return [['hash'], ['future'], ['version']];
    }

    #[DataProvider('unavailableArticleSources')]
    public function test_changed_current_article_source_does_not_expose_fields_or_allow_new_series_publication(string $case): void
    {
        [$alpha, $beta] = $this->articles();
        $series = $this->series([$alpha->slug, $beta->slug]);
        if ($case === 'hash') {
            $alpha->currentPublication->update(['content_hash' => str_repeat('0', 64)]);
        } elseif ($case === 'future') {
            $alpha->currentPublication->update(['published_at' => now()->addHour()]);
        } else {
            $alpha->update(['current_version' => 99]);
        }
        $before = $this->snapshot();
        $this->get($series->publicPath())->assertOk()->assertDontSee('مقالهٔ الف')->assertDontSee('نام صریح الف')->assertSee('data-series-unavailable', false)->assertSee('مقالهٔ ب');
        $this->actingAs($this->admin)->postJson('/admin/content/'.$series->id.'/publish', ['revision' => $series->revision])->assertUnprocessable()->assertJsonValidationErrors('article_slugs');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_invalid_series_snapshot_and_nonarticle_reference_with_matching_hash_fail_closed_in_public_and_rss(): void
    {
        [$alpha] = $this->articles();
        $series = $this->series([$alpha->slug]);
        app(ContentRedirects::class)->create($this->admin, $alpha, 'old-series-article95');
        foreach ([$series, $alpha] as $page) {
            $definition = [...$page->currentPublication->definition, 'article_slugs' => [$alpha->slug, $alpha->slug]];
            $page->currentPublication->update(['definition' => $definition, 'content_hash' => app(ContentPublishing::class)->hash($definition)]);
        }
        $before = $this->snapshot();
        $this->get($series->publicPath())->assertNotFound();
        $this->get($alpha->publicPath())->assertNotFound();
        $this->get('/journal/old-series-article95')->assertNotFound();
        $this->get('/series')->assertOk()->assertViewHas('series', fn ($rows) => $rows->total() === 0);
        $this->get('/sitemap.xml')->assertDontSee($series->publicPath(), false)->assertDontSee($alpha->publicPath(), false);
        $this->get('/journal/feed.xml')->assertDontSee($alpha->publicPath(), false)->assertDontSee('/series/', false);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_series_directory_uses_only_valid_public_titles_literal_filters_and_safe_pagination(): void
    {
        [$alpha] = $this->articles();
        for ($i = 0; $i < 13; $i++) {
            $this->series([$alpha->slug], 'search-series-'.$i, ['title' => $i === 0 ? '<img src=x onerror=window.seriesXss=1> %_' : 'مجموعه '.$i]);
        }
        $this->series([$alpha->slug], 'private-series95', ['title' => 'عنوان خصوصی فهرست'], false);
        $this->get('/series?unknown=private-token')->assertOk()->assertViewHas('series', fn ($rows) => $rows->total() === 13 && $rows->count() === 12)->assertSee('page=2', false)->assertDontSee('unknown=')->assertDontSee('private-token')->assertDontSee('عنوان خصوصی فهرست')->assertSee('&lt;img src=x', false)->assertDontSee('<img src=x onerror=', false);
        $this->get('/series?page=2')->assertOk()->assertSee('مجموعه 12');
        $this->get('/series?q=%25_')->assertOk()->assertViewHas('series', fn ($rows) => $rows->total() === 1)->assertHeader('X-Robots-Tag', 'noindex, follow')->assertSee('<link rel="canonical" href="'.rtrim(config('app.url'), '/').'/series">', false);
        $this->getJson('/series?page=0')->assertUnprocessable();
        $this->getJson('/series?q[]=bad')->assertUnprocessable();
    }

    public function test_rich_introduction_is_safe_and_series_do_not_become_rss_articles_or_accept_other_roles(): void
    {
        [$alpha] = $this->articles();
        $series = $this->series([$alpha->slug], extra: ['document' => ['version' => 1, 'blocks' => [['type' => 'heading', 'level' => 2, 'children' => [['text' => 'مقدمه قالب‌دار مجموعه']]], ['type' => 'paragraph', 'children' => [['text' => '<script>window.seriesXss=1</script>']]]]]]);
        $this->get($series->publicPath())->assertOk()->assertSee('<h2 id="content-block-1">مقدمه قالب‌دار مجموعه</h2>', false)->assertSee('&lt;script&gt;window.seriesXss', false)->assertDontSee('<script>window.seriesXss', false);
        $this->get('/sitemap.xml')->assertSee($series->publicPath(), false);
        $this->get('/journal/feed.xml')->assertDontSee('/series/', false)->assertSee($alpha->publicPath(), false);
        foreach (['student', 'coach', 'org_admin'] as $role) {
            $user = User::factory()->create();
            $user->roles()->attach(Role::where('key', $role)->value('id'));
            $before = $this->snapshot();
            $this->actingAs($user)->postJson('/admin/content', ['kind' => 'series', 'slug' => 'unauthorized-series95', 'definition' => $this->definition(['article_slugs' => [$alpha->slug]])])->assertForbidden();
            $this->postJson('/admin/content/'.$series->id.'/publish', ['revision' => $series->revision])->assertForbidden();
            $this->patchJson('/admin/content/'.$series->id.'/draft', ['revision' => $series->revision, 'definition' => $series->draft])->assertForbidden();
            $this->assertSame($before, $this->snapshot());
        }
        Http::assertNothingSent();
    }
}
