@extends('public.layout')
@section('content')
<article><header class="public-heading"><a href="{{ route('public.authors', absolute: false) }}" class="text-link">نویسندگان ←</a><h1>{{ $definition['title'] }}</h1><p class="public-lead">{{ $definition['excerpt'] }}</p></header><div class="public-prose glass">@include('public.content-body', ['definition' => $definition])</div></article>
<section class="consultation-section"><h2>مقاله‌های این نویسنده</h2>@if($articles->isEmpty())<p class="public-empty">هنوز مقاله‌ای در این صفحه منتشر نشده است.</p>@else<div class="public-grid">@foreach($articles as $article)@include('public.article-card')@endforeach</div>@endif
@include('public.pagination', ['paginator' => $articles])</section>
@endsection
