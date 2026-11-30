<script setup>
import { Head, Link, useForm } from "@inertiajs/vue3";
import { watch } from "vue";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import CohortManagementFields from "../Components/CohortManagementFields.vue";
import CohortManagementDefinition from "../Components/CohortManagementDefinition.vue";
import { fa } from "../dates";
const props = defineProps({
    course: Object,
    cohorts: Object,
    requestKey: String,
});
const create = useForm({
    request_key: props.requestKey,
    definition: {
        title: "",
        format: "hybrid",
        capacity: 25,
        starts_at: "",
        registration_open: false,
    },
    reviewed: false,
});
watch(
    () => JSON.stringify(create.definition),
    () => {
        create.reviewed = false;
    },
);
watch(
    () => props.requestKey,
    (key) => {
        create.request_key = key;
    },
);
</script>
<template>
    <Head :title="'نوبت‌های برگزاری: ' + course.title" />
    <Shell title="نوبت‌های برگزاری" role="admin">
        <Link href="/admin/courses" class="text-link">مدیریت دوره‌ها</Link>
        <section class="page-intro">
            <div>
                <h1>{{ course.title }}</h1>
                <p class="muted">
                    نوبت تازه بسازید یا مشخصات و ظرفیت نوبت‌های قبلی را مدیریت
                    کنید.
                </p>
            </div>
        </section>
        <p v-if="!course.is_published" class="notice">
            دوره خصوصی است؛ نوبت‌های باز هم تا انتشار خود دوره در کاتالوگ و
            ثبت‌نام تازه نمایش ندارند.
        </p>
        <details class="glass panel-card" data-cohort-create-section>
            <summary>افزودن نوبت برگزاری</summary>
            <form
                class="form-stack"
                data-cohort-create
                @submit.prevent="
                    create.post('/admin/courses/' + course.id + '/cohorts')
                "
            >
                <input
                    type="hidden"
                    name="request_key"
                    :value="create.request_key"
                />
                <CohortManagementFields :definition="create.definition" />
                <p class="caption muted">
                    نوبت تازه با تنظیم مالی و برنامه اقساط غیرفعال ساخته می‌شود؛
                    آن‌ها را پس از ساخت از مدیریت دوره تعیین کنید.
                </p>
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="create.reviewed"
                        name="cohort_reviewed"
                    />مشخصات، ظرفیت، شروع و وضعیت ثبت‌نام این نوبت را بررسی
                    کرده‌ام و ساخت آن را تأیید می‌کنم.</label
                >
                <p
                    v-for="(error, key) in create.errors"
                    :key="key"
                    class="error"
                >
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="create.processing || !create.reviewed"
                >
                    ساخت نوبت
                </button>
            </form>
        </details>
        <p v-if="!cohorts.data.length" class="muted" data-cohorts-empty>
            هنوز نوبتی برای این دوره ساخته نشده است.
        </p>
        <article
            v-for="cohort in cohorts.data"
            :key="cohort.id"
            class="glass panel-card"
            data-cohort-row
        >
            <CohortManagementDefinition :definition="cohort" />
            <p class="caption muted">
                ثبت‌نام فعال و رزرو معتبر: {{ fa(cohort.occupied) }} · صندلی
                سازمانی تعهدشده و استفاده‌نشده: {{ fa(cohort.reserved) }} ·
                ظرفیت آزاد فعلی:
                {{
                    fa(
                        Math.max(
                            0,
                            cohort.capacity - cohort.occupied - cohort.reserved,
                        ),
                    )
                }}
            </p>
            <Link
                :href="'/admin/cohorts/' + cohort.id + '/edit'"
                class="btn secondary"
                >ویرایش نوبت و سابقه</Link
            >
        </article>
        <Pagination :page="cohorts" />
    </Shell>
</template>
