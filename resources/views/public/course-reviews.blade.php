<section class="consultation-section" data-public-course-reviews>
    <h2>نظرهای منتشرشده درباره دوره</h2>
    <p class="muted">نظرها با نام نمایشی انتخابی صاحب نظر، رضایت صریح و بررسی مدیریت منتشر می‌شوند.</p>
    @if($review_count)
        <p data-public-review-summary>میانگین {{ \App\Services\PublicFormatting::number($review_mean) }} از ۵، از {{ \App\Services\PublicFormatting::number($review_count) }} نظر منتشرشده و قابل‌نمایش؛ گرد شده تا یک رقم اعشار.</p>
        <div class="public-grid">
            @foreach($reviews as $review)
                <article class="glass public-card public-course-review" data-public-course-review>
                    <h3>{{ $review['display_name'] }}</h3><p>امتیاز {{ \App\Services\PublicFormatting::number($review['rating']) }} از ۵</p>
                    <p class="public-course-review-body">{{ $review['body'] }}</p>
                    <p class="muted caption">انتشار: <time data-public-date datetime="{{ $review['published_at']->toIso8601String() }}">{{ $review['published_at']->copy()->timezone('Asia/Tehran')->format('Y/m/d H:i') }} میلادی</time></p>
                </article>
            @endforeach
        </div>
        @include('public.pagination', ['paginator' => $reviews])
    @else
        <p class="public-empty" data-public-reviews-empty>هنوز نظری منتشر نشده است.</p>
    @endif
    <a href="/course-reviews" class="btn secondary">{{ auth()->check() ? 'نظرهای من و شرایط ثبت نظر' : 'ورود برای ثبت یا مدیریت نظر من' }}</a>
</section>
