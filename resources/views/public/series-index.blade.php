@extends('public.layout')
@section('content')
<section class="public-heading"><span class="public-eyebrow">مجله کاردرست</span><h1>مجموعه‌های مطالعه</h1><p class="public-lead">مقاله‌های مرتبط، به ترتیب پیشنهادی مطالعه.</p></section>
<form method="get" action="{{ route('public.series-index', absolute: false) }}" class="public-filter glass"><label>جست‌وجوی مجموعه<input name="q" value="{{ $query }}" maxlength="100" placeholder="عنوان مجموعه"></label><button class="btn primary">جست‌وجو</button>@if($query !== '')<a href="{{ route('public.series-index', absolute: false) }}" class="text-link">پاک‌کردن جست‌وجو</a>@endif</form>
@if($series->isEmpty())<p class="public-empty">هنوز مجموعه‌ای با این شرایط منتشر نشده است.</p>@else<div class="public-grid">@foreach($series as $entry)<article class="public-card public-series-card glass" data-public-series-card><h2><a href="{{ $entry->publicPath() }}">{{ $entry->currentPublication->definition['title'] }}</a></h2><p>{{ $entry->currentPublication->definition['excerpt'] }}</p><a href="{{ $entry->publicPath() }}" class="text-link">معرفی و ترتیب مقاله‌ها ←</a></article>@endforeach</div>@endif
@include('public.pagination', ['paginator' => $series])
@endsection
