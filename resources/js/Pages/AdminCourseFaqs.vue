<script setup>
import { Head, Link } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import { fa } from "../dates";
defineProps({ courses: Object });
</script>
<template>
    <Head title="پرسش‌های متداول دوره" />
    <Shell title="پرسش‌های متداول دوره" role="admin">
        <section class="page-intro">
            <div>
                <h1>پرسش‌های متداول دوره</h1>
                <p class="muted">
                    متن هر دوره را خصوصی آماده و پس از بررسی منتشر کنید.
                </p>
            </div>
        </section>
        <p v-if="!courses.data.length" class="muted" data-faq-empty>
            هنوز دوره‌ای ثبت نشده است.
        </p>
        <article
            v-for="course in courses.data"
            :key="course.id"
            class="glass panel-card"
            data-faq-course
        >
            <h2>{{ course.title }}</h2>
            <p class="muted">
                {{ course.is_published ? "دوره منتشرشده" : "دوره خصوصی" }} ·
                {{
                    course.faq?.current_version
                        ? "نسخه " +
                          fa(course.faq.current_version) +
                          (course.faq.available
                              ? "؛ نمایش باز"
                              : "؛ نمایش بسته")
                        : "بدون انتشار پرسش‌ها"
                }}
            </p>
            <Link
                :href="'/admin/course-faqs/' + course.id"
                class="btn secondary"
                >مدیریت پرسش‌ها</Link
            >
        </article>
        <Pagination :page="courses" />
    </Shell>
</template>
