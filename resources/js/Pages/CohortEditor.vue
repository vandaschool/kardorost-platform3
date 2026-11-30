<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import CohortManagementFields from "../Components/CohortManagementFields.vue";
import CohortManagementDefinition from "../Components/CohortManagementDefinition.vue";
import { fa, dateTime } from "../dates";
const props = defineProps({
    course: Object,
    cohort: Object,
    inputStartsAt: String,
    revision: Number,
    fingerprint: String,
    occupied: Number,
    reserved: Number,
    changes: Object,
    history: Object,
    historyInvalid: Boolean,
});
const definition = () => ({
    title: props.cohort.title,
    format: props.cohort.format,
    capacity: props.cohort.capacity,
    starts_at: props.inputStartsAt,
    registration_open: props.cohort.registration_open,
});
const form = useForm({
    revision: props.revision,
    fingerprint: props.fingerprint,
    definition: definition(),
    reviewed: false,
});
const saved = ref(JSON.stringify(form.definition));
const dirty = computed(() => saved.value !== JSON.stringify(form.definition));
watch(
    () => [props.cohort.id, props.revision, props.fingerprint],
    () => {
        form.revision = props.revision;
        form.fingerprint = props.fingerprint;
        form.definition = definition();
        saved.value = JSON.stringify(form.definition);
        form.reviewed = false;
        form.clearErrors();
    },
);
watch(
    () => JSON.stringify(form.definition),
    () => {
        form.reviewed = false;
    },
);
</script>
<template>
    <Head :title="'ویرایش نوبت: ' + cohort.title" />
    <Shell title="مشخصات نوبت برگزاری" role="admin">
        <Link
            :href="'/admin/courses/' + course.id + '/cohorts'"
            class="text-link"
            >نوبت‌های {{ course.title }}</Link
        >
        <section class="page-intro">
            <div>
                <h1>مشخصات نوبت برگزاری</h1>
                <p class="muted">
                    بستن ثبت‌نام تازه یا ویرایش مشخصات، ثبت‌نام آموزشی، قرارداد
                    مالی و جلسه‌های قبلی را حذف یا جابه‌جا نمی‌کند.
                </p>
            </div>
        </section>
        <section class="glass panel-card" data-cohort-current>
            <CohortManagementDefinition :definition="cohort" />
            <p class="caption muted">
                ثبت‌نام فعال و رزرو معتبر: {{ fa(occupied) }} · صندلی سازمانی
                تعهدشده و استفاده‌نشده: {{ fa(reserved) }}
            </p>
            <p class="muted">
                ظرفیت تازه باید دست‌کم
                {{ fa(Math.max(1, occupied + reserved)) }} باشد؛ ظرفیت و تعهدها
                هنگام ثبت دوباره بررسی می‌شوند.
            </p>
            <div class="button-row">
                <Link href="/admin/courses" class="text-link"
                    >تنظیم مالی نوبت‌ها</Link
                >
                <Link :href="'/teaching/' + course.id" class="text-link"
                    >مدیریت آموزش و جلسه‌ها</Link
                >
            </div>
        </section>
        <section class="glass panel-card">
            <h2>ویرایش نوبت</h2>
            <form
                class="form-stack"
                data-cohort-edit
                @submit.prevent="
                    form.patch('/admin/cohorts/' + cohort.id, {
                        preserveScroll: true,
                    })
                "
            >
                <CohortManagementFields
                    :definition="form.definition"
                    :minimum-capacity="Math.max(1, occupied + reserved)"
                />
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="form.reviewed"
                        name="cohort_reviewed"
                        :disabled="!dirty"
                    />مشخصات، ظرفیت، شروع و وضعیت ثبت‌نام همین نوبت را بررسی
                    کرده‌ام و ثبت تغییرات را تأیید می‌کنم.</label
                >
                <p v-for="(error, key) in form.errors" :key="key" class="error">
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="form.processing || !dirty || !form.reviewed"
                >
                    ثبت تغییرات نوبت
                </button>
            </form>
        </section>
        <section
            v-if="changes?.data.length"
            class="glass panel-card"
            data-cohort-history
        >
            <h2>سابقه نوبت</h2>
            <p v-for="change in changes.data" :key="change.number">
                <Link
                    :href="
                        '/admin/cohorts/' +
                        cohort.id +
                        '/edit?change=' +
                        change.number
                    "
                    class="text-link"
                    >{{ change.action === "created" ? "ساخت" : "ویرایش" }}
                    {{ fa(change.number) }}</Link
                >
                · {{ dateTime(change.recorded_at) }}
            </p>
            <Pagination :page="changes" />
            <p v-if="historyInvalid" class="notice">
                این سابقه قابل تأیید یا خواندن نیست؛ مشخصات جاری تغییری نکرده
                است.
            </p>
            <template v-if="history"
                ><h3>پیش از تغییر {{ fa(history.number) }}</h3>
                <CohortManagementDefinition :definition="history.before" />
                <h3>پس از تغییر {{ fa(history.number) }}</h3>
                <CohortManagementDefinition :definition="history.after"
            /></template>
        </section>
    </Shell>
</template>
