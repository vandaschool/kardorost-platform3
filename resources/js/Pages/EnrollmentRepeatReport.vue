<script setup>
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import JalaliDateInput from "../Components/JalaliDateInput.vue";
import Pagination from "../Components/Pagination.vue";
import Empty from "../Components/Empty.vue";
import { fa, dateTime } from "../dates";
const props = defineProps({
    filters: Object,
    summary: Object,
    records: Object,
    export_url: String,
    generated_at: String,
});
const form = useForm({ ...props.filters });
const statuses = {
    all: "همه وضعیت‌ها",
    active: "فعال",
    pending_payment: "در انتظار پرداخت",
    cancelled: "لغوشده",
    expired: "منقضی‌شده",
};
function apply() {
    form.get("/admin/reports/enrollment-repeat", {
        preserveScroll: true,
        preserveState: false,
    });
}
</script>
<template>
    <Head title="تکرار ثبت‌نام" />
    <Shell title="تکرار ثبت‌نام" role="admin">
        <section class="page-intro">
            <div>
                <span class="eyebrow">رکوردهای ثبت‌نام، با تعریف روشن</span>
                <h1>تکرار ثبت‌نام در دورهٔ دیگر</h1>
                <p class="muted">زمان تهیه: {{ dateTime(generated_at) }}</p>
            </div>
            <Link href="/admin/reports" class="text-link"
                >گزارش‌های مالی و عملیاتی</Link
            >
        </section>
        <form
            class="glass panel-card stack-form repeat-filters"
            data-repeat-filters
            @submit.prevent="apply"
        >
            <label
                >از تاریخ<JalaliDateInput
                    v-model="form.from"
                    label="شروع بازه"
                    required
            /></label>
            <label
                >تا تاریخ<JalaliDateInput
                    v-model="form.to"
                    label="پایان بازه"
                    required
            /></label>
            <label
                >وضعیت فعلی رکوردهای بازه<select
                    v-model="form.status"
                    name="repeat_status"
                >
                    <option
                        v-for="(label, key) in statuses"
                        :key="key"
                        :value="key"
                    >
                        {{ label }}
                    </option>
                </select></label
            >
            <div class="button-row">
                <button class="btn primary" :disabled="form.processing">
                    نمایش گزارش</button
                ><a :href="export_url" class="btn secondary" data-repeat-export
                    >دریافت همهٔ ردیف‌ها (CSV)</a
                >
            </div>
            <p
                v-for="(error, key) in form.errors"
                :key="key"
                class="field-error"
                role="alert"
            >
                {{ error }}
            </p>
        </form>
        <section
            class="repeat-metrics consultation-section"
            aria-label="شاخص‌های تکرار ثبت‌نام"
        >
            <article class="glass panel-card">
                <h2>حساب‌های دارای رکورد</h2>
                <strong data-repeat-accounts>{{ fa(summary.accounts) }}</strong>
                <p class="muted">هر حساب فقط یک‌بار</p>
            </article>
            <article class="glass panel-card">
                <h2>با رکورد قبلی در دورهٔ دیگر</h2>
                <strong data-repeat-count>{{
                    fa(summary.repeated_accounts)
                }}</strong>
                <p class="muted">{{ fa(summary.other_accounts) }} حساب دیگر</p>
            </article>
            <article class="glass panel-card">
                <h2>سهم حساب‌های دارای تکرار</h2>
                <strong data-repeat-percent>{{
                    summary.repeat_percent === null
                        ? "—"
                        : fa(summary.repeat_percent) + "٪"
                }}</strong>
                <p class="muted">{{ fa(summary.records) }} رکورد در بازه</p>
            </article>
        </section>
        <section
            class="glass panel-card consultation-section"
            data-repeat-definition
        >
            <h2>فرمول و محدودیت داده</h2>
            <p>
                مخرج: تعداد حساب‌های متمایز با حداقل یک رکورد ساخته‌شده در بازه
                و وضعیت انتخابی. صورت: از همین حساب‌ها، کسانی که یک رکورد بازه
                پس از رکوردی در دورهٔ متفاوت دارند. درصد، صورت تقسیم بر مخرج ضرب
                در صد است؛ برای مخرج صفر درصد نداریم.
            </p>
            <p>
                رکورد قبلی می‌تواند پیش از بازه یا در همان بازه و با هر وضعیت
                فعلی باشد. نوبت دیگرِ همان دوره تکرار محسوب نمی‌شود. زمان ایجاد
                برابر با شناسهٔ کوچک‌تر مرتب می‌شود. بازه از ابتدای روز اول تا
                پایان روز آخر به وقت تهران و حداکثر ۳۶۶ روز است؛ رکورد آینده پس
                از زمان تهیه شمرده نمی‌شود.
            </p>
            <p class="muted">
                این شاخص خرید قطعی، بازگشت به سایت، حضور یا مهارت را اثبات
                نمی‌کند؛ ثبت‌نام رایگان، پوشش سازمانی و رکورد لغوشده یا در
                انتظار هم طبق فیلتر می‌آیند. مبنا زمان ایجاد رکورد فعلی است؛
                احیای همان رکورد رویداد تازه نیست. سابقهٔ کامل تغییر وضعیت،
                نگهداشت گروهی و منبع جذب در این گزارش محاسبه نمی‌شوند.
            </p>
        </section>
        <section class="glass panel-card consultation-section">
            <h2>حساب‌های همین بازه</h2>
            <p class="caption muted">
                {{ fa(records.total) }} حساب؛ ترتیب آخرین رکورد بازه و سپس
                شناسهٔ حساب نزولی است. خروجی CSV شامل همهٔ حساب‌های همین شرایط
                است و فقط صفحهٔ جاری را صادر نمی‌کند.
            </p>
            <template v-if="records.data.length"
                ><article
                    v-for="row in records.data"
                    :key="row.id"
                    :data-repeat-account="row.id"
                    class="repeat-account"
                >
                    <div class="repeat-account-heading">
                        <div class="grow">
                            <strong>{{ row.name }}</strong
                            ><small dir="ltr">{{ row.phone }}</small
                            ><small>شناسه {{ fa(row.id) }}</small>
                        </div>
                        <span
                            class="badge"
                            :class="row.is_repeat ? 'teal' : 'neutral'"
                            >{{
                                row.is_repeat ? "دارای تکرار" : "بدون تکرار"
                            }}</span
                        >
                    </div>
                    <p>
                        {{ fa(row.records_count) }} رکورد ·
                        {{ fa(row.courses_count) }} دورهٔ متمایز در بازه
                    </p>
                    <p class="caption muted">
                        اولین رکورد بازه: {{ dateTime(row.first_enrollment_at)
                        }}<br />آخرین رکورد بازه:
                        {{ dateTime(row.last_enrollment_at) }}
                    </p>
                    <Link
                        :href="'/admin/users?user_id=' + row.id"
                        class="text-link"
                        >مدیریت همین حساب</Link
                    >
                </article></template
            >
            <Empty
                v-else
                icon="Activity"
                :title="
                    records.total
                        ? 'این صفحه خالی است'
                        : 'رکوردی با این شرایط وجود ندارد'
                "
                text="بازه یا وضعیت را تغییر دهید؛ هیچ حساب نمونه‌ای اضافه نمی‌شود."
            />
            <Link
                v-if="records.total && !records.data.length"
                :href="records.first_page_url"
                class="text-link"
                data-repeat-first-page
                >بازگشت به صفحه اول</Link
            >
            <Pagination :page="records" />
        </section>
    </Shell>
</template>
<style scoped>
.repeat-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr));
    gap: 18px;
}
.repeat-filters > * {
    min-width: 0;
}
.repeat-filters .button-row {
    align-self: end;
    flex-wrap: wrap;
}
.repeat-metrics {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr));
    gap: 18px;
}
.repeat-metrics strong {
    font-size: 2rem;
}
.repeat-account {
    border-bottom: 1px solid var(--line);
    padding: 24px 0;
    overflow-wrap: anywhere;
}
.repeat-account:last-of-type {
    border-bottom: 0;
}
.repeat-account-heading {
    display: flex;
    gap: 16px;
    align-items: start;
    flex-wrap: wrap;
}
.repeat-account-heading .grow {
    flex: 1 1 220px;
    min-width: 0;
}
.repeat-account-heading small {
    display: block;
    margin-top: 8px;
}
</style>
