<?php

namespace Tests\Feature;

use App\Models\ContentPage;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentPublishing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ContentSeriesConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $other;

    private ContentPage $alpha;

    private ContentPage $beta;

    private ContentPage $series;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual ordered-article row-lock races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->other = User::factory()->create();
        foreach ([$this->admin, $this->other] as $user) {
            $user->roles()->attach(Role::where('key', 'admin')->value('id'));
        }
        $service = app(ContentPublishing::class);
        $definition = ['title' => 'Software-only series95', 'excerpt' => 'Software-only95', 'body' => 'Software-only95'];
        foreach (['alpha', 'beta'] as $key) {
            $article = $service->create($this->admin, 'article', 'race-'.$key.'95', $definition);
            $service->publish($this->admin, $article, 1);
            $this->{$key} = $article->fresh();
        }
        $this->series = $service->create($this->admin, 'series', 'series-race95', [...$definition, 'article_slugs' => [$this->alpha->slug, $this->beta->slug]]);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (['content_redirects', 'content_schedules', 'content_publications', 'content_pages'] as $table) {
                DB::table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function snapshot(): array
    {
        $state = [];
        foreach (['content_pages', 'content_publications', 'content_schedules', 'audit_events'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    }

    private function process(User $actor, ContentPage $page, string $action, int $scheduleId = 0): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$page=\App\Models\ContentPage::findOrFail((int)$argv[2]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql,$bindings)use(&$seen){if(!$seen&&str_contains($sql,'for update')&&in_array('article',$bindings,true)){$seen=true;echo "ARTICLE_LOCK\n";flush();}});try{$s=app(\App\Services\ContentPublishing::class);match($argv[3]){'publish'=>$s->publish($actor,$page,$page->revision),'schedule'=>$s->schedule($actor,$page,$page->revision,\Carbon\CarbonImmutable::now()->addHour(),true),'availability'=>$s->availability($actor,$page,$page->revision,true),'process'=>$s->processSchedule(\App\Models\ContentSchedule::findOrFail((int)$argv[4]))};echo 'FINISHED';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $actor->id, (string) $page->id, $action, (string) $scheduleId], base_path(), null, null, 20);
    }

    public static function transitions(): array
    {
        return [['publish'], ['schedule'], ['availability'], ['process']];
    }

    #[DataProvider('transitions')]
    public function test_article_hidden_while_series_waits_is_rechecked_before_each_public_transition(string $action): void
    {
        $service = app(ContentPublishing::class);
        $scheduleId = 0;
        if ($action === 'availability') {
            $service->publish($this->admin, $this->series, 1);
            $this->series->refresh();
            $service->availability($this->admin, $this->series, $this->series->revision, false);
        } elseif ($action === 'process') {
            $schedule = $service->schedule($this->admin, $this->series, 1, CarbonImmutable::now()->addHour(), true);
            $schedule->update(['scheduled_for' => now()->subMinute()]);
            $scheduleId = $schedule->id;
        }
        $this->series->refresh();
        $process = $this->process($this->admin, $this->series, $action, $scheduleId);
        $expected = null;
        try {
            DB::transaction(function () use ($process, &$expected) {
                ContentPage::whereKey($this->alpha->id)->lockForUpdate()->firstOrFail();
                $process->start();
                $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'ARTICLE_LOCK')), $process->getErrorOutput());
                app(ContentPublishing::class)->availability($this->other, $this->alpha, $this->alpha->revision, false);
                $expected = $this->snapshot();
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringEndsWith($action === 'process' ? 'FINISHED' : 'INVALID', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        if ($action === 'process') {
            $this->assertDatabaseHas('content_schedules', ['id' => $scheduleId, 'status' => 'blocked', 'reason' => 'invalid_content']);
            $this->assertDatabaseCount('content_publications', 2);
            $this->assertFalse($this->series->fresh()->available);
        } else {
            $this->assertSame($expected, $this->snapshot());
        }
    }

    public function test_two_series_with_reverse_reading_order_can_publish_concurrently_without_lock_order_deadlock(): void
    {
        $service = app(ContentPublishing::class);
        $reverse = $service->create($this->other, 'series', 'reverse-series95', [...$this->series->draft, 'article_slugs' => [$this->beta->slug, $this->alpha->slug]]);
        $processes = [$this->process($this->admin, $this->series, 'publish'), $this->process($this->other, $reverse, 'publish')];
        try {
            DB::transaction(function () use ($processes) {
                ContentPage::whereKey($this->alpha->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $process->start();
                    $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'ARTICLE_LOCK')), $process->getErrorOutput());
                }
            });
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertStringEndsWith('FINISHED', $process->getOutput());
            }
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
        $this->assertSame([$this->alpha->slug, $this->beta->slug], $this->series->fresh()->currentPublication->definition['article_slugs']);
        $this->assertSame([$this->beta->slug, $this->alpha->slug], $reverse->fresh()->currentPublication->definition['article_slugs']);
        $this->assertDatabaseCount('content_publications', 4);
    }
}
