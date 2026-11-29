@extends('public.layout')
@section('content')
<section class="public-heading"><span class="public-eyebrow">مجله کاردرست</span><h1>نویسندگان</h1><p class="public-lead">آشنایی با نویسندگان معرفی‌شده در کاردرست.</p></section>
<form method="get" action="{{ route('public.authors', absolute: false) }}" class="public-filter glass"><label>جست‌وجوی نویسنده<input name="q" value="{{ $query }}" maxlength="100" placeholder="نام نویسنده"></label><button class="btn primary">جست‌وجو</button>@if($query !== '')<a href="{{ route('public.authors', absolute: false) }}" class="text-link">پاک‌کردن جست‌وجو</a>@endif</form>
@if($profiles->isEmpty())<p class="public-empty">هنوز نویسنده‌ای با این شرایط معرفی نشده است.</p>@else<div class="public-grid">@foreach($profiles as $profile)<article class="public-card public-author-card glass" data-public-author-card><h2><a href="{{ $profile->publicPath() }}">{{ $profile->currentPublication->definition['title'] }}</a></h2><p>{{ $profile->currentPublication->definition['excerpt'] }}</p><a href="{{ $profile->publicPath() }}" class="text-link">معرفی و مقاله‌ها ←</a></article>@endforeach</div>@endif
@include('public.pagination', ['paginator' => $profiles])
@endsection
