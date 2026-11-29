<?php

namespace App\Services;

use App\Models\ContentPage;
use Illuminate\Validation\ValidationException;

class ContentAuthors
{
    public function slug(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || strlen($value) < 3 || strlen($value) > 80 || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $value)) {
            throw ValidationException::withMessages(['author_slug' => 'نشانی صفحهٔ نویسنده باید سه تا هشتاد حرف کوچک انگلیسی، عدد یا خط تیره باشد.']);
        }

        return $value;
    }

    public function metadata(string $kind, array $definition): ?string
    {
        $slug = $this->slug($definition['author_slug'] ?? null);
        if ($slug !== null && ($kind !== 'article' || app(ContentBylines::class)->normalize($definition['byline'] ?? null) === null)) {
            throw ValidationException::withMessages(['author_slug' => 'پیوند صفحهٔ نویسنده تنها برای مقاله با نام نویسندهٔ صریح مجاز است.']);
        }

        return $slug;
    }

    public function validateReference(string $kind, array $definition, bool $public): void
    {
        $slug = $this->metadata($kind, $definition);
        if ($slug === null) {
            return;
        }
        $author = ContentPage::where('kind', 'author')->where('slug', $slug)->lockForUpdate()->first();
        if (! $author || ($public && app(ContentPublishing::class)->publicDefinition($author) === null)) {
            throw ValidationException::withMessages(['author_slug' => 'صفحهٔ نویسنده در دسترس نیست؛ برای انتشار مقاله، ابتدا صفحهٔ نویسنده را منتشر کنید.']);
        }
    }

    public function publicPath(array $definition): ?string
    {
        try {
            $slug = $this->metadata('article', $definition);
            $author = $slug === null ? null : ContentPage::where('kind', 'author')->where('slug', $slug)->with('currentPublication')->first();

            return $author && app(ContentPublishing::class)->publicDefinition($author) !== null ? route('public.author', ['slug' => $slug], absolute: false) : null;
        } catch (ValidationException) {
            return null;
        }
    }
}
