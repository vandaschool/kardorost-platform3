<?php

namespace App\Services;

use App\Models\ContentPage;
use Illuminate\Validation\ValidationException;

class ContentSeries
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['article_slugs' => $message]);
    }

    /** @return list<string> */
    public function normalize(mixed $input): array
    {
        if ($input === null) {
            return [];
        }
        if (! is_array($input) || ! array_is_list($input) || count($input) > 40) {
            $this->fail('تا چهل نشانی متفاوت مقاله به ترتیب مطالعه وارد کنید.');
        }
        $slugs = [];
        foreach ($input as $slug) {
            if (! is_string($slug) || strlen($slug) < 3 || strlen($slug) > 80 || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || in_array($slug, $slugs, true)) {
                $this->fail('هر نشانی مقاله باید متفاوت و شامل سه تا هشتاد حرف کوچک انگلیسی، عدد یا خط تیره باشد.');
            }
            $slugs[] = $slug;
        }

        return $slugs;
    }

    /** @return list<string> */
    public function metadata(string $kind, array $definition, bool $public = false): array
    {
        $slugs = $this->normalize($definition['article_slugs'] ?? null);
        if ($kind !== 'series' && $slugs !== []) {
            $this->fail('فهرست مرتب مقاله‌ها تنها برای مجموعهٔ مطالعه مجاز است.');
        }
        if ($kind === 'series' && $public && $slugs === []) {
            $this->fail('برای انتشار مجموعه، دست‌کم یک مقالهٔ منتشرشده انتخاب کنید.');
        }

        return $slugs;
    }

    public function validateReferences(string $kind, array $definition, bool $public): void
    {
        $slugs = $this->metadata($kind, $definition, $public);
        if ($slugs === []) {
            return;
        }
        $articles = ContentPage::where('kind', 'article')->whereIn('slug', $slugs)->orderBy('id')->lockForUpdate()->get();
        if ($articles->count() !== count($slugs) || ($public && $articles->contains(fn ($article) => app(ContentPublishing::class)->publicDefinition($article) === null))) {
            $this->fail('مقالهٔ انتخاب‌شده در دسترس نیست؛ برای انتشار مجموعه، همهٔ مقاله‌ها باید منتشرشده و دارای نمایش فعال باشند.');
        }
    }

    /** @return list<array{position: int, article: ?ContentPage}> */
    public function items(array $definition): array
    {
        $slugs = $this->metadata('series', $definition, true);
        $articles = ContentPage::where('kind', 'article')->whereIn('slug', $slugs)->with('currentPublication')->get()->keyBy('slug');
        $items = [];
        foreach ($slugs as $index => $slug) {
            $article = $articles->get($slug);
            $items[] = ['position' => $index + 1, 'article' => $article && app(ContentPublishing::class)->publicDefinition($article) !== null ? $article : null];
        }

        return $items;
    }
}
