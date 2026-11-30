<script setup>
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import { watch } from "vue";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import CourseReviewDefinition from "../Components/CourseReviewDefinition.vue";
import CourseReviewHistory from "../Components/CourseReviewHistory.vue";
defineOptions({ name: "AdminCourseReviews" });
const props = defineProps({
    reviews: Object,
    state: String,
    selected: Object,
    eligible: Boolean,
    history: Object,
});
const form = useForm({
    revision: props.selected?.revision,
    action: "publish",
    reviewed: false,
    note: "",
});
const withdrawal = useForm({ revision: props.selected?.revision, reason: "" });
watch(
    () => props.selected?.id + ":" + props.selected?.revision,
    () => {
        form.revision = props.selected?.revision;
        form.action = "publish";
        form.reviewed = false;
        form.note = "";
        form.clearErrors();
        withdrawal.revision = props.selected?.revision;
        withdrawal.reason = "";
        withdrawal.clearErrors();
    },
);
const labels = {
    draft: "پیش‌نویس",
    submitted: "در انتظار بررسی",
    approved: "نسخه بررسی‌شده",
    rejected: "نیازمند اصلاح",
};
</script>
<template>
    <Head title="بررسی نظرهای دوره" /><Shell
        title="بررسی نظرهای دوره"
        role="admin"
    >
        <section class="page-intro">
            <div>
                <h1>بررسی نظرهای دوره</h1>
                <p class="muted">
                    فقط نسخه‌ای را منتشر کنید که نام نمایشی، متن و رضایت همان
                    نسخه بررسی شده است. نام واقعی حساب به متن عمومی اضافه
                    نمی‌شود.
                </p>
            </div>
        </section>
        <label
            >وضعیت<select
                :value="state"
                name="course_review_state"
                @change="
                    router.get('/admin/course-reviews', {
                        state: $event.target.value,
                    })
                "
            >
                <option value="all">همه</option>
                <option v-for="(label, key) in labels" :key="key" :value="key">
                    {{ label }}
                </option>
            </select></label
        >
        <p
            v-if="!reviews.data.length"
            class="muted"
            data-course-review-admin-empty
        >
            نظری با این وضعیت وجود ندارد.
        </p>
        <article
            v-for="row in reviews.data"
            :key="row.id"
            class="glass panel-card consultation-section"
            :data-admin-course-review="row.id"
        >
            <h2>{{ row.course.title }}</h2>
            <p>
                {{ row.owner.name }} · {{ row.owner.phone }} ·
                {{ labels[row.state] }}
            </p>
            <Link
                :href="'/admin/course-reviews/' + row.id"
                class="btn secondary"
                >مشاهده نسخه و سوابق</Link
            >
        </article>
        <Pagination :links="reviews.links" />
        <section
            v-if="selected"
            class="glass panel-card consultation-section form-stack"
            data-course-review-admin-selected
        >
            <h2>{{ selected.course.title }}</h2>
            <p class="caption muted">
                حساب صاحب نظر، فقط در مدیریت: {{ selected.owner.name }} ·
                {{ selected.owner.phone }}
            </p>
            <h3>پیش‌نویس فعلی، خصوصی</h3>
            <CourseReviewDefinition :definition="selected.draft" />
            <template v-if="selected.submission"
                ><h3>نسخه ارسالی برای بررسی</h3>
                <CourseReviewDefinition
                    :definition="selected.submission.definition"
                />
                <p v-if="selected.submission.note" class="course-review-text">
                    یادداشت خصوصی: {{ selected.submission.note }}
                </p></template
            >
            <p
                v-if="!eligible || selected.submission?.source_active === false"
                class="caption muted"
            >
                شرایط فعلی حساب یا ثبت‌نام نسخه برای انتشار برقرار نیست. رد کردن
                و بستن نمایش برای مدیریت ممکن است.
            </p>
            <form
                v-if="
                    selected.state === 'submitted' &&
                    selected.submission?.status === 'pending'
                "
                class="form-stack"
                data-course-review-admin-review
                @submit.prevent="
                    form.post(
                        '/admin/course-reviews/' + selected.id + '/review',
                        { preserveScroll: true },
                    )
                "
            >
                <label
                    >نتیجه بررسی<select
                        v-model="form.action"
                        name="review_action"
                    >
                        <option value="publish">انتشار نسخه بررسی‌شده</option>
                        <option value="reject">نیازمند اصلاح</option>
                    </select></label
                >
                <label v-if="form.action === 'publish'" class="check-label"
                    ><input
                        v-model="form.reviewed"
                        name="review_admin_reviewed"
                        type="checkbox"
                        required
                    />نام نمایشی، متن و رضایت همین نسخه را بررسی کردم.</label
                >
                <label
                    >یادداشت خصوصی برای صاحب نظر<textarea
                        v-model="form.note"
                        name="review_admin_note"
                        :required="form.action === 'reject'"
                        minlength="3"
                        maxlength="2000"
                        rows="3"
                    />
                </label>
                <p
                    v-for="(error, key) in form.errors"
                    :key="key"
                    role="alert"
                    class="field-error"
                >
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="
                        form.processing ||
                        (form.action === 'publish' &&
                            (!eligible ||
                                !selected.submission.source_active ||
                                !selected.submission.definition))
                    "
                >
                    ثبت نتیجه همین نسخه
                </button>
            </form>
            <template v-if="selected.published"
                ><h3>آخرین نسخه منتشرشده</h3>
                <CourseReviewDefinition
                    :definition="selected.published.definition"
                />
                <p class="caption muted">
                    {{
                        selected.public_enabled
                            ? "نمایش باز است؛ شرایط عمومی نیز کنترل می‌شوند."
                            : "نمایش عمومی بسته است."
                    }}
                </p></template
            >
            <form
                v-if="selected.public_enabled || selected.state === 'submitted'"
                class="form-stack"
                data-course-review-admin-withdraw
                @submit.prevent="
                    withdrawal.post(
                        '/admin/course-reviews/' + selected.id + '/withdraw',
                        { preserveScroll: true },
                    )
                "
            >
                <label
                    >دلیل خصوصی بستن نمایش یا بررسی<textarea
                        v-model="withdrawal.reason"
                        name="review_admin_reason"
                        minlength="3"
                        maxlength="2000"
                        rows="3"
                        required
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
                    بستن نمایش و بررسی با حفظ سابقه
                </button>
            </form>
        </section>
        <CourseReviewHistory :history="history" />
    </Shell>
</template>
