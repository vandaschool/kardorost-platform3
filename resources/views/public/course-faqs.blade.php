@if(count($faqs))
<section class="consultation-section" data-public-course-faqs>
    <h2>پرسش‌های متداول دوره</h2>
    @foreach($faqs as $faq)
        <details class="glass public-card public-course-faq" data-public-course-faq>
            <summary>{{ $faq['question'] }}</summary>
            <p>{{ $faq['answer'] }}</p>
        </details>
    @endforeach
</section>
@endif
