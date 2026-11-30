<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import CourseReviewDefinition from "../Components/CourseReviewDefinition.vue";
import CourseReviewHistory from "../Components/CourseReviewHistory.vue";
import { fa } from "../dates";
const props = defineProps({
    course: Object,
    review: Object,
    can_edit: Boolean,
    public_consent: String,
    history: Object,
    role: String,
});
function definition() {
    return {
        display_name: props.review?.draft?.display_name ?? "",
        rating: props.review?.draft?.rating ?? "",
        body: props.review?.draft?.body ?? "",
    };
}
const draft = useForm({
    revision: props.review?.revision ?? 0,
    definition: definition(),
});
const saved = ref(JSON.stringify(draft.definition));
const dirty = computed(() => saved.value !== JSON.stringify(draft.definition));
const submission = useForm({
    revision: props.review?.revision,
    public_consent: false,
});
const withdrawal = useForm({ revision: props.review?.revision, reason: "" });
const labels = {
    draft: "پیش‌نویس خصوصی",
    submitted: "در انتظار بررسی مدیریت",
    approved: "نسخه بررسی‌شده",
    rejected: "نیازمند اصلاح",
};
watch(
    () => props.review?.revision,
    (revision) => {
        if (!dirty.value) {
            draft.definition = definition();
            saved.value = JSON.stringify(draft.definition);
        }
        draft.revision = revision ?? 0;
        submission.revision = revision;
        submission.public_consent = false;
        withdrawal.revision = revision;
    },
);
watch(
    () => props.course.id,
    () => {
        draft.definition = definition();
        draft.revision = props.review?.revision ?? 0;
        saved.value = JSON.stringify(draft.definition);
        draft.clearErrors();
        submission.clearErrors();
        submission.public_consent = false;
        withdrawal.clearErrors();
        withdrawal.reason = "";
    },
);
function save() {
    const sent = JSON.stringify(draft.definition);
    draft.post("/course-reviews/" + props.course.id, {
        preserveScroll: true,
        onSuccess: () => (saved.value = sent),
    });
}
</script>
<template>
    <Head :title="'نظر من درباره ' + course.title" /><Shell
        title="نظر من درباره دوره"
        :role="role"
    >
        <section class="page-intro">
            <div>
                <Link href="/course-reviews" class="text-link"
                    >همه نظرهای من</Link
                >
                <h1>{{ course.title }}</h1>
                <p v-if="review" class="muted">
                    وضعیت: {{ labels[review.state] }}
                </p>
            </div>
            <a
                v-if="course.is_published"
                :href="'/catalog/' + course.slug"
                class="btn secondary"
                >صفحه عمومی دوره</a
            >
        </section>
        <p v-if="!can_edit" class="muted">
            برای ویرایش و ارسال تازه، حساب دانشجویی فعال با موبایل تأییدشده و
            ثبت‌نام فعال این دوره لازم است. سوابق و بستن نمایش نظر قبلی همچنان
            در اختیار شماست.
        </p>
        <form
            v-if="can_edit"
            class="glass panel-card form-stack"
            data-course-review-draft
            @submit.prevent="save"
        >
            <h2>پیش‌نویس خصوصی</h2>
            <p class="caption muted">
                نام نمایشی را خودتان انتخاب کنید؛ نام حساب خودکار به نظر اضافه
                نمی‌شود. این پیش‌نویس با ذخیره‌کردن عمومی نمی‌شود.
            </p>
            <label
                >نام نمایشی انتخابی<input
                    v-model="draft.definition.display_name"
                    name="review_display_name"
                    minlength="1"
                    maxlength="80"
                    required
            /></label>
            <label
                >امتیاز من<select
                    v-model.number="draft.definition.rating"
                    name="review_rating"
                    required
                >
                    <option disabled value="">امتیاز را انتخاب کنید</option>
                    <option
                        v-for="value in [1, 2, 3, 4, 5]"
                        :key="value"
                        :value="value"
                    >
                        {{ fa(value) }} از {{ fa(5) }}
                    </option>
                </select></label
            >
            <label
                >متن نظر<textarea
                    v-model="draft.definition.body"
                    name="review_body"
                    minlength="3"
                    maxlength="4000"
                    rows="6"
                    required
                />
            </label>
            <p
                v-for="(error, key) in draft.errors"
                :key="key"
                role="alert"
                class="field-error"
            >
                {{ error }}
            </p>
            <button class="btn primary" :disabled="draft.processing">
                ذخیره پیش‌نویس خصوصی
            </button>
        </form>
        <section
            v-if="review"
            class="glass panel-card consultation-section form-stack"
        >
            <h2>نسخه ذخیره‌شده برای بررسی</h2>
            <CourseReviewDefinition :definition="review.draft" />
            <p v-if="dirty" class="caption muted">
                تغییرات فرم هنوز ذخیره نشده‌اند؛ پیش از ارسال، آن‌ها را ذخیره
                کنید.
            </p>
            <p class="caption muted">
                برای نمایش عمومی، حساب دانشجویی و ثبت‌نام مربوط به همان نسخه
                باید فعال بمانند. نام، امتیاز و متن نسخه منتشرشده تا بررسی نسخه
                تازه ثابت می‌مانند.
            </p>
            <form
                v-if="
                    can_edit &&
                    ['draft', 'rejected'].includes(review.state) &&
                    review.draft
                "
                class="form-stack"
                data-course-review-submit
                @submit.prevent="
                    submission.post(
                        '/course-reviews/' + course.id + '/submit',
                        { preserveScroll: true },
                    )
                "
            >
                <label class="check-label"
                    ><input
                        v-model="submission.public_consent"
                        type="checkbox"
                        name="review_public_consent"
                        required
                    />{{ public_consent }}</label
                >
                <p
                    v-for="(error, key) in submission.errors"
                    :key="key"
                    role="alert"
                    class="field-error"
                >
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="submission.processing || dirty"
                >
                    ارسال همین نسخه برای بررسی انتشار
                </button>
            </form>
            <p
                v-if="review.submission?.note"
                class="caption course-review-text"
                data-course-review-note
            >
                یادداشت خصوصی بررسی: {{ review.submission.note }}
            </p>
        </section>
        <section
            v-if="review?.published"
            class="glass panel-card consultation-section form-stack"
            data-course-review-published
        >
            <h2>آخرین نسخه منتشرشده</h2>
            <p class="caption muted">
                {{
                    review.public_enabled
                        ? "نمایش باز است؛ شرایط حساب، ثبت‌نام و انتشار دوره نیز کنترل می‌شود."
                        : "نمایش عمومی این نظر اکنون بسته است."
                }}
            </p>
            <CourseReviewDefinition :definition="review.published.definition" />
        </section>
        <form
            v-if="
                review &&
                (review.public_enabled || review.state === 'submitted')
            "
            class="glass panel-card consultation-section form-stack"
            data-course-review-withdraw
            @submit.prevent="
                withdrawal.post('/course-reviews/' + course.id + '/withdraw', {
                    preserveScroll: true,
                })
            "
        >
            <h2>انصراف از نمایش یا بررسی</h2>
            <p class="caption muted">
                نمایش عمومی و بررسی در انتظار بسته می‌شوند و سابقه باقی می‌ماند.
                انتشار بعدی به رضایت تازه شما و بررسی مدیریت نیاز دارد.
            </p>
            <label
                >توضیح اختیاری<textarea
                    v-model="withdrawal.reason"
                    name="review_withdraw_reason"
                    maxlength="2000"
                    rows="2"
                />
            </label>
            <p
                v-for="(error, key) in withdrawal.errors"
                :key="key"
                role="alert"
                class="field-error"
            >
                {{ error }}
            </p>
            <button class="btn secondary" :disabled="withdrawal.processing">
                بستن نمایش و بررسی نظر من
            </button>
        </form>
        <CourseReviewHistory :history="history" />
    </Shell>
</template>
