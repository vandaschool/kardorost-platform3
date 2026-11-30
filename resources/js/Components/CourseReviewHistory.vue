<script setup>
import Pagination from "./Pagination.vue";
import CourseReviewDefinition from "./CourseReviewDefinition.vue";
import { dateTime, fa } from "../dates";
defineProps({ history: Object });
const labels = {
    pending: "در انتظار بررسی",
    published: "منتشرشده",
    rejected: "نیازمند اصلاح",
    withdrawn: "بررسی متوقف شده",
};
</script>
<template>
    <details
        v-if="history"
        class="glass panel-card consultation-section"
        data-course-review-history
    >
        <summary>سوابق خصوصی ارسال، انتشار و انصراف</summary>
        <p class="caption muted">
            این بخش خصوصی است و برای شما و مدیریت نمایش داده می‌شود.
        </p>
        <h2>نسخه‌های ارسالی</h2>
        <article
            v-for="row in history.submissions.data"
            :key="row.review_revision"
            class="panel-card form-stack"
        >
            <strong
                >نسخه {{ fa(row.review_revision) }} ·
                {{ labels[row.status] }}</strong
            >
            <p class="caption muted">
                رضایت ثبت‌شده: {{ dateTime(row.consented_at) }}
            </p>
            <CourseReviewDefinition :definition="row.definition" />
            <p v-if="row.note" class="course-review-text">
                یادداشت خصوصی بررسی: {{ row.note }}
            </p>
        </article>
        <Pagination :links="history.submissions.links" />
        <h2>تاریخچه انتشار</h2>
        <p v-if="!history.publications.data.length" class="muted">
            نسخه‌ای منتشر نشده است.
        </p>
        <article
            v-for="row in history.publications.data"
            :key="row.number"
            class="panel-card form-stack"
        >
            <strong
                >انتشار {{ fa(row.number) }} ·
                {{ dateTime(row.published_at) }}</strong
            >
            <CourseReviewDefinition :definition="row.definition" />
        </article>
        <Pagination :links="history.publications.links" />
        <h2>بستن نمایش یا بررسی</h2>
        <p v-if="!history.withdrawals.length" class="muted">
            سابقه‌ای ثبت نشده است.
        </p>
        <p
            v-for="(row, index) in history.withdrawals"
            :key="index"
            class="course-review-text"
        >
            {{ row.by_owner ? "انصراف صاحب نظر" : "بستن توسط مدیریت" }} ·
            {{ dateTime(row.created_at) }} · {{ row.reason }}
        </p>
    </details>
</template>
