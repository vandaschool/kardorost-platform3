<script setup>
import { Head, Link } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
defineProps({ courses: Object, role: String });
const labels = {
    draft: "پیش‌نویس خصوصی",
    submitted: "در انتظار بررسی",
    approved: "نسخه بررسی‌شده",
    rejected: "نیازمند اصلاح",
};
</script>
<template>
    <Head title="نظرهای من درباره دوره‌ها" /><Shell
        title="نظرهای دوره"
        :role="role"
    >
        <section class="page-intro">
            <div>
                <h1>نظرهای من درباره دوره‌ها</h1>
                <p class="muted">
                    برای ثبت یا به‌روزرسانی نظر، حساب دانشجویی تأییدشده و
                    ثبت‌نام فعال در همین دوره لازم است. انتشار عمومی با نام
                    نمایشی انتخابی شما، رضایت صریح و بررسی مدیریت انجام می‌شود.
                </p>
            </div>
        </section>
        <p v-if="!courses.data.length" class="muted" data-course-reviews-empty>
            پس از ثبت‌نام فعال در یک دوره، می‌توانید پیش‌نویس نظر خود را اینجا
            ثبت کنید. سوابق و امکان انصراف نظرهای قبلی متعلق به حساب شما
            می‌مانند.
        </p>
        <article
            v-for="course in courses.data"
            :key="course.id"
            class="glass panel-card consultation-section"
            :data-own-course-review="course.id"
        >
            <h2>{{ course.title }}</h2>
            <p v-if="course.review" class="caption muted">
                {{ labels[course.review.state] }} ·
                {{
                    course.review.public_enabled
                        ? "نمایش عمومی باز است؛ شرایط حساب و ثبت‌نام هم بررسی می‌شوند."
                        : "نمایش عمومی بسته است."
                }}
            </p>
            <Link
                :href="'/course-reviews/' + course.id"
                class="btn secondary"
                >{{
                    course.review
                        ? "مشاهده و مدیریت نظر من"
                        : "نوشتن پیش‌نویس نظر"
                }}</Link
            >
        </article>
        <Pagination :links="courses.links" />
    </Shell>
</template>
