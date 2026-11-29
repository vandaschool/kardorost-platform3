@php($byline = app(\App\Services\ContentBylines::class)->display($definition['byline'] ?? null))
@php($authorPath = app(\App\Services\ContentAuthors::class)->publicPath($definition))
@if($byline !== null)<p class="public-byline" data-public-article-byline>نویسنده: @if($authorPath)<a href="{{ $authorPath }}" data-public-author-link><bdi dir="auto">{{ $byline }}</bdi></a>@else<bdi dir="auto">{{ $byline }}</bdi>@endif</p>@endif
