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

class ContentAuthorsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['name' => 'نام محرمانه حساب ناشر']);
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function definition(array $extra = []): array
    {
        return [...['title' => 'معرفی عمومی نویسنده', 'excerpt' => 'خلاصه عمومی نویسنده', 'body' => 'متن معرفی عمومی', 'meta_description' => ''], ...$extra];
    }

    private function page(string $kind = 'author', string $slug = 'reviewed-author93', array $extra = [], bool $public = true): ContentPage
    {
        $service = app(ContentPublishing::class);
        $page = $service->create($this->admin, $kind, $slug, $this->definition($extra));
        if ($public) {
            $service->publish($this->admin, $page, 1);
        }

        return $page->fresh();
    }

    private function article(array $extra = [], string $slug = 'linked-article93'): ContentPage
    {
        return $this->page('article', $slug, ['title' => 'مقاله عمومی مرتبط', 'byline' => 'نام ثبت‌شده مقاله', 'author_slug' => 'reviewed-author93', ...$extra]);
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['content_pages', 'content_publications', 'content_schedules', 'content_redirects', 'audit_events'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    public function test_empty_catalogue_never_creates_profiles_or_copies_account_identity(): void
    {
        $before = $this->snapshot();
        $this->get('/authors')->assertOk()->assertSee('هنوز نویسنده‌ای')->assertDontSee($this->admin->name)->assertDontSee($this->admin->email);
        $this->get('/authors/reviewed-author93')->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('content_pages', 0);
    }

    public function test_omitted_reference_keeps_old_definition_and_hash_and_plain_byline(): void
    {
        $service = app(ContentPublishing::class);
        $old = $service->definition($this->definition(['byline' => 'نام ثابت']));
        foreach ([null, ''] as $value) {
            $new = $service->definition($this->definition(['byline' => 'نام ثابت', 'author_slug' => $value]));
            $this->assertSame($old, $new);
            $this->assertSame($service->hash($old), $service->hash($new));
        }
        $article = $this->page('article', 'legacy-no-profile', ['byline' => 'نام ثابت']);
        $this->get($article->publicPath())->assertOk()->assertSee('نام ثابت')->assertDontSee('data-public-author-link', false);
    }

    public function test_author_publication_is_explicit_versioned_and_independent_of_article_and_page_slugs(): void
    {
        $author = $this->page(public: false);
        $service = app(ContentPublishing::class);
        $this->get('/authors')->assertDontSee('معرفی عمومی نویسنده');
        $this->get($author->publicPath())->assertNotFound();
        $this->assertSame('/authors/reviewed-author93', $author->publicPath());
        $service->publish($this->admin, $author, $author->revision);
        $author->refresh();
        $old = $author->currentPublication->getAttributes();
        $this->page('article', $author->slug, ['title' => 'مقاله هم‌نشانی']);
        $this->page('page', $author->slug, ['title' => 'صفحه هم‌نشانی']);
        $service->draft($this->admin, $author, $author->revision, $this->definition(['title' => 'نام خصوصی بعدی', 'body' => 'زندگی‌نامه محرمانه']));
        foreach (['/authors', $author->publicPath()] as $url) {
            $this->get($url)->assertOk()->assertSee('معرفی عمومی نویسنده')->assertDontSee('نام خصوصی بعدی')->assertDontSee('زندگی‌نامه محرمانه')->assertDontSee($this->admin->name);
        }
        $this->get('/journal/'.$author->slug)->assertSee('مقاله هم‌نشانی');
        $this->get('/pages/'.$author->slug)->assertSee('صفحه هم‌نشانی');
        $this->get('/sitemap.xml')->assertSee('/authors/'.$author->slug, false);
        $this->get('/journal/feed.xml')->assertDontSee('/authors/'.$author->slug, false);
        $author->refresh();
        $service->publish($this->admin, $author, $author->revision);
        $this->assertSame($old, $author->publications()->where('number', 1)->sole()->getAttributes());
        $this->get($author->publicPath())->assertSee('نام خصوصی بعدی');
        Http::assertNothingSent();
    }

    public function test_reference_is_frozen_and_private_edits_never_change_public_article_or_author_page(): void
    {
        $author = $this->page();
        $article = $this->article(['tags' => ['مسیر'], 'category' => 'حرفه']);
        $original = $article->currentPublication->getAttributes();
        $alias = app(ContentRedirects::class)->create($this->admin, $article, 'old-linked93');
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $article, $article->revision, [...$article->draft, 'author_slug' => '', 'byline' => 'نام خصوصی مقاله']);
        $service->draft($this->admin, $author, $author->revision, $this->definition(['title' => 'نام محرمانه نویسنده']));
        foreach ([$article->publicPath(), '/journal', '/'] as $url) {
            $this->get($url)->assertOk()->assertSee('href="/authors/reviewed-author93"', false)->assertSee('نام ثبت‌شده مقاله')->assertDontSee('نام خصوصی مقاله')->assertDontSee('نام محرمانه نویسنده');
        }
        $this->get($author->publicPath())->assertSee('مقاله عمومی مرتبط')->assertSee('نام ثبت‌شده مقاله');
        $this->get($alias->sourcePath())->assertRedirect($article->publicPath());
        $author->refresh();
        $service->availability($this->admin, $author, $author->revision, false);
        $hidden = $this->snapshot();
        $this->get($article->publicPath())->assertOk()->assertSee('نام ثبت‌شده مقاله')->assertDontSee('data-public-author-link', false);
        $this->get($author->publicPath())->assertNotFound();
        $this->get('/authors')->assertDontSee('معرفی عمومی نویسنده');
        $this->get('/sitemap.xml')->assertDontSee('/authors/reviewed-author93', false);
        $this->assertSame($hidden, $this->snapshot());
        $author->refresh();
        $service->availability($this->admin, $author, $author->revision, true);
        $this->get($article->publicPath())->assertSee('data-public-author-link', false);
        $article->refresh();
        $service->publish($this->admin, $article, $article->revision);
        $this->get($author->publicPath())->assertDontSee('مقاله عمومی مرتبط');
        $this->get($article->publicPath())->assertSee('نام خصوصی مقاله')->assertDontSee('data-public-author-link', false);
        $this->assertSame($original, $article->publications()->where('number', 1)->sole()->getAttributes());
        $this->assertSame(['مسیر'], $article->fresh()->draft['tags']);
    }

    public static function invalidReferences(): array
    {
        return [[[]], [0], [false], ['../private'], ['https://example.test/name'], ['name?x=1'], ['two words'], ['UPPER'], ['ab'], [str_repeat('a', 81)], ["bad\nslug"], ['نام']];
    }

    #[DataProvider('invalidReferences')]
    public function test_invalid_reference_rejected_without_content_or_audit(mixed $value): void
    {
        $page = $this->page('article', 'valid-without-author');
        $before = $this->snapshot();
        $this->actingAs($this->admin)->patchJson('/admin/content/'.$page->id.'/draft', ['revision' => $page->revision, 'definition' => $this->definition(['byline' => 'نام صریح', 'author_slug' => $value])])->assertUnprocessable()->assertJsonValidationErrors('author_slug');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_private_profile_can_be_drafted_but_publication_schedule_and_visibility_require_current_public_profile(): void
    {
        $author = $this->page(public: false);
        $article = $this->page('article', 'linked-article93', ['author_slug' => $author->slug, 'byline' => 'نام صریح'], false);
        $before = $this->snapshot();
        foreach ([fn () => app(ContentPublishing::class)->publish($this->admin, $article, $article->revision), fn () => app(ContentPublishing::class)->schedule($this->admin, $article, $article->revision, CarbonImmutable::now()->addHour(), true)] as $action) {
            try {
                $action();
                $this->fail('Private profile reference published.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('author_slug', $e->errors());
            }
            $this->assertSame($before, $this->snapshot());
        }
        $service = app(ContentPublishing::class);
        $service->publish($this->admin, $author, $author->revision);
        $service->publish($this->admin, $article, $article->revision);
        $article->refresh();
        $service->availability($this->admin, $article, $article->revision, false);
        $author->refresh();
        $service->availability($this->admin, $author, $author->revision, false);
        $article->refresh();
        $before = $this->snapshot();
        $this->actingAs($this->admin)->postJson('/admin/content/'.$article->id.'/availability', ['revision' => $article->revision, 'available' => true])->assertUnprocessable()->assertJsonValidationErrors('author_slug');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_profile_missing_credit_and_nonarticle_chains_are_rejected(): void
    {
        $this->page();
        foreach ([['article', ['author_slug' => 'does-not-exist', 'byline' => 'نام']], ['article', ['author_slug' => 'reviewed-author93']], ['author', ['author_slug' => 'reviewed-author93', 'byline' => 'نام']], ['page', ['author_slug' => 'reviewed-author93', 'byline' => 'نام']]] as [$kind, $definition]) {
            $before = $this->snapshot();
            $this->actingAs($this->admin)->postJson('/admin/content', ['kind' => $kind, 'slug' => 'invalid-chain93', 'definition' => $this->definition($definition)])->assertUnprocessable()->assertJsonValidationErrors('author_slug');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_scheduled_article_is_blocked_if_author_hidden_before_execution_and_original_version_remains(): void
    {
        $author = $this->page();
        $article = $this->article();
        $service = app(ContentPublishing::class);
        $service->draft($this->admin, $article, $article->revision, [...$article->draft, 'title' => 'مقاله برنامه‌ریزی‌شده خصوصی']);
        $article->refresh();
        $at = CarbonImmutable::now()->addHour();
        $schedule = $service->schedule($this->admin, $article, $article->revision, $at, true);
        $original = $article->currentPublication->getAttributes();
        $service->availability($this->admin, $author, $author->revision, false);
        $this->travelTo($at->addMinute());
        $this->assertSame('blocked', $service->processSchedule($schedule));
        $this->assertSame('invalid_content', $schedule->fresh()->reason);
        $this->assertSame($original, $article->currentPublication->fresh()->getAttributes());
        $this->assertSame('reviewed-author93', $schedule->fresh()->definition['author_slug']);
        $this->get($article->publicPath())->assertOk()->assertSee('مقاله عمومی مرتبط')->assertDontSee('مقاله برنامه‌ریزی‌شده خصوصی')->assertDontSee('data-public-author-link', false);
        $this->travelBack();
    }

    public function test_author_page_can_use_existing_scheduled_publication_without_aliases_or_fake_credentials(): void
    {
        $author = $this->page(public: false);
        $service = app(ContentPublishing::class);
        $at = CarbonImmutable::now()->addHour();
        $schedule = $service->schedule($this->admin, $author, $author->revision, $at, true);
        $this->get($author->publicPath())->assertNotFound();
        $this->travelTo($at->addMinute());
        $this->assertSame('published', $service->processSchedule($schedule));
        $this->get($author->publicPath())->assertOk();
        $author->refresh();
        $before = $this->snapshot();
        $this->actingAs($this->admin)->postJson('/admin/content/'.$author->id.'/redirects', ['from_slug' => 'old-author93'])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
        $this->get('/journal/feed.xml')->assertDontSee('/authors/', false);
        $this->travelBack();
    }

    public static function unavailableSources(): array
    {
        return [['hash'], ['future'], ['version'], ['missing-credit'], ['invalid-reference'], ['nonarticle-reference']];
    }

    #[DataProvider('unavailableSources')]
    public function test_invalid_snapshot_is_excluded_from_catalogue_detail_sitemap_and_link_without_rewriting_history(string $case): void
    {
        $author = $this->page();
        $article = $this->article();
        $row = $case === 'missing-credit' || $case === 'invalid-reference' ? $article : $author;
        $publication = $row->currentPublication;
        if ($case === 'hash') {
            $publication->update(['content_hash' => str_repeat('0', 64)]);
        } elseif ($case === 'future') {
            $publication->update(['published_at' => now()->addHour()]);
        } elseif ($case === 'version') {
            $row->update(['current_version' => 99]);
        } else {
            $definition = [...$publication->definition, 'author_slug' => $case === 'invalid-reference' ? '/outside' : 'reviewed-author93'];
            if ($case === 'missing-credit') {
                unset($definition['byline']);
            } else {
                $definition['byline'] = 'نام صریح';
            }
            $publication->update(['definition' => $definition, 'content_hash' => app(ContentPublishing::class)->hash($definition)]);
        }
        $before = $this->snapshot();
        $this->get($row->publicPath())->assertNotFound();
        if ($row->kind === 'author') {
            $this->get('/authors')->assertDontSee('data-public-author-card', false);
            $this->get($article->publicPath())->assertOk()->assertSee('نام ثبت‌شده مقاله')->assertDontSee('data-public-author-link', false);
        } else {
            $this->get($author->publicPath())->assertOk()->assertDontSee('مقاله عمومی مرتبط');
            $this->get('/journal/feed.xml')->assertDontSee('/journal/linked-article93', false);
        }
        $this->get('/sitemap.xml')->assertDontSee($row->publicPath(), false);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_republishing_rich_author_introduction_never_rewrites_article_credit_or_version(): void
    {
        $author = $this->page();
        $article = $this->article();
        $originalArticle = $article->currentPublication->getAttributes();
        $originalAuthor = $author->currentPublication->getAttributes();
        $service = app(ContentPublishing::class);
        $document = ['version' => 1, 'blocks' => [['type' => 'heading', 'level' => 2, 'children' => [['text' => 'معرفی تازه نویسنده']]], ['type' => 'paragraph', 'children' => [['text' => '<script>window.authorXss=1</script>']]]]];
        $service->draft($this->admin, $author, $author->revision, $this->definition(['title' => 'نام تازه معرفی عمومی', 'document' => $document]));
        $this->get($author->publicPath())->assertDontSee('نام تازه معرفی عمومی');
        $author->refresh();
        $service->publish($this->admin, $author, $author->revision);
        $this->get($author->publicPath())->assertOk()->assertSee('نام تازه معرفی عمومی')->assertSee('<h2 id="content-block-1">معرفی تازه نویسنده</h2>', false)->assertDontSee('<script>window.authorXss', false)->assertSee('&lt;script&gt;window.authorXss', false)->assertSee('نام ثبت‌شده مقاله');
        $this->get($article->publicPath())->assertOk()->assertSee('نام ثبت‌شده مقاله')->assertDontSee('نام تازه معرفی عمومی');
        $this->assertSame($originalArticle, $article->currentPublication->fresh()->getAttributes());
        $this->assertSame($originalAuthor, $author->publications()->where('number', 1)->sole()->getAttributes());
    }

    public function test_literal_name_search_and_pagination_only_use_valid_published_titles_and_validated_query(): void
    {
        for ($index = 0; $index < 13; $index++) {
            $this->page(slug: 'author-page-'.$index, extra: ['title' => $index === 0 ? '<img src=x onerror=window.authorXss=1> %_' : 'نام عمومی '.$index]);
        }
        $private = $this->page(slug: 'private-author93', extra: ['title' => 'نام خصوصی فهرست'], public: false);
        $this->get('/authors?evil=private-token')->assertOk()->assertSee('page=2', false)->assertDontSee('evil=')->assertDontSee('private-token')->assertDontSee('نام خصوصی فهرست')->assertSee('&lt;img src=x', false)->assertDontSee('<img src=x onerror=', false);
        $this->get('/authors?page=2')->assertOk()->assertSee('نام عمومی 12')->assertDontSee('نام خصوصی فهرست');
        $this->get('/authors?q=%25_&evil=private-token')->assertOk()->assertSee('&lt;img src=x', false)->assertDontSee('نام عمومی 1')->assertHeader('X-Robots-Tag', 'noindex, follow')->assertSee('<link rel="canonical" href="'.rtrim(config('app.url'), '/').'/authors">', false);
        $this->get('/authors?q=نام خصوصی')->assertOk()->assertDontSee($private->publicPath(), false);
        foreach (['q' => [], 'page' => 0] as $key => $value) {
            $this->getJson('/authors?'.http_build_query([$key => $value === [] ? ['bad'] : $value]))->assertUnprocessable();
        }
    }

    public function test_three_other_roles_cannot_create_publish_or_link_authors_and_admin_sees_private_version_history(): void
    {
        $author = $this->page();
        $article = $this->article();
        foreach (['student', 'coach', 'org_admin'] as $role) {
            $user = User::factory()->create();
            $user->roles()->attach(Role::where('key', $role)->value('id'));
            $before = $this->snapshot();
            $this->actingAs($user)->postJson('/admin/content', ['kind' => 'author', 'slug' => 'unauthorized93', 'definition' => $this->definition()])->assertForbidden();
            $this->postJson('/admin/content/'.$author->id.'/publish', ['revision' => $author->revision])->assertForbidden();
            $this->patchJson('/admin/content/'.$article->id.'/draft', ['revision' => $article->revision, 'definition' => $article->draft])->assertForbidden();
            $this->assertSame($before, $this->snapshot());
        }
        $this->actingAs($this->admin)->get('/admin/content/'.$article->id)->assertInertia(fn (Assert $view) => $view->where('page.draft.author_slug', 'reviewed-author93')->where('publications.data.0.definition.author_slug', 'reviewed-author93'));
    }
}
