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

class ContentAuthorsConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $other;

    private ContentPage $author;

    private ContentPage $article;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual author-reference row-lock races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->other = User::factory()->create();
        foreach ([$this->admin, $this->other] as $user) {
            $user->roles()->attach(Role::where('key', 'admin')->value('id'));
        }
        $service = app(ContentPublishing::class);
        $definition = ['title' => 'Software-only author93', 'excerpt' => 'Software-only93', 'body' => 'Software-only93'];
        $this->author = $service->create($this->admin, 'author', 'author-race93', $definition);
        $service->publish($this->admin, $this->author, 1);
        $this->author->refresh();
        $this->article = $service->create($this->admin, 'article', 'article-race93', [...$definition, 'byline' => 'Explicit frozen credit', 'author_slug' => $this->author->slug]);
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

    public static function transitions(): array
    {
        return [['publish'], ['schedule'], ['availability'], ['process']];
    }

    #[DataProvider('transitions')]
    public function test_author_hidden_while_reference_waits_is_rechecked_before_public_transition(string $action): void
    {
        $service = app(ContentPublishing::class);
        $scheduleId = 0;
        if ($action === 'availability') {
            $service->publish($this->admin, $this->article, 1);
            $this->article->refresh();
            $service->availability($this->admin, $this->article, $this->article->revision, false);
        } elseif ($action === 'process') {
            $schedule = $service->schedule($this->admin, $this->article, 1, CarbonImmutable::now()->addHour(), true);
            $schedule->update(['scheduled_for' => now()->subMinute()]);
            $scheduleId = $schedule->id;
        }
        $this->article->refresh();
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$page=\App\Models\ContentPage::findOrFail((int)$argv[2]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql,$bindings)use(&$seen){if(!$seen&&str_contains($sql,'for update')&&in_array('author',$bindings,true)){$seen=true;echo "AUTHOR_LOCK\n";flush();}});try{$s=app(\App\Services\ContentPublishing::class);match($argv[3]){'publish'=>$s->publish($actor,$page,$page->revision),'schedule'=>$s->schedule($actor,$page,$page->revision,\Carbon\CarbonImmutable::now()->addHour(),true),'availability'=>$s->availability($actor,$page,$page->revision,true),'process'=>$s->processSchedule(\App\Models\ContentSchedule::findOrFail((int)$argv[4]))};echo 'FINISHED';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}
CODE;
        $process = new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, (string) $this->article->id, $action, (string) $scheduleId], base_path(), null, null, 20);
        $expected = null;
        try {
            DB::transaction(function () use ($process, &$expected) {
                ContentPage::whereKey($this->author->id)->lockForUpdate()->firstOrFail();
                $process->start();
                $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'AUTHOR_LOCK')), $process->getErrorOutput());
                app(ContentPublishing::class)->availability($this->other, $this->author, $this->author->revision, false);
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
            $this->assertDatabaseCount('content_publications', 1);
            $this->assertFalse($this->article->fresh()->available);
        } else {
            $this->assertSame($expected, $this->snapshot());
        }
    }
}
