<script setup>
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import { computed, watch } from "vue";
import Pagination from "../Components/Pagination.vue";
import Shell from "../Layouts/Shell.vue";
import Empty from "../Components/Empty.vue";
import Icon from "../Components/Icon.vue";
const props = defineProps({
    enrollments: Array,
    paymentEnabled: Boolean,
    progress: Object,
    filters: Object,
    pagination: Object,
});
const filters = useForm({ ...props.filters });
const filtered = computed(() =>
    Object.entries(props.filters || {}).some(
        ([key, value]) =>
            value != null &&
            value !== "" &&
            !(["status", "funding"].includes(key) && value === "all"),
    ),
);
watch(
    () => props.filters,
    (next) => {
        filters.defaults(next);
        Object.assign(filters, next);
    },
);
function search() {
    filters.get("/learning", { preserveState: true, preserveScroll: true });
}
function clearFilters() {
    router.get("/learning", {}, { preserveState: true, preserveScroll: true });
}
const fa = (n) => new Intl.NumberFormat("fa-IR").format(n);
const status = {
    active: "ثبت‌نام فعال",
    pending_payment: "در انتظار پرداخت",
    cancelled: "لغوشده",
    expired: "پایان مهلت رزرو",
};
const money = (n) => new Intl.NumberFormat("fa-IR").format(n / 10);
</script>
<template>
    <Head title="یادگیری من" /><Shell title="یادگیری من"
        ><section class="page-intro">
            <div>
                <span class="eyebrow">ادامه مسیر شما</span>
                <h1>یادگیری من</h1>
                <p class="muted">دوره‌ها و وضعیت ثبت‌نامتان، در یک جای مشخص.</p>
            </div>
            <Link href="/courses" class="btn secondary"
                ><Icon name="Plus" :size="17" />کشف دوره جدید</Link
            >
        </section>
        <section class="glass panel-card">
            <form
                class="learning-directory-filters"
                data-learning-filters
                @submit.prevent="search"
            >
                <label
                    >عنوان دوره یا نوبت<input
                        v-model="filters.q"
                        name="learning_q"
                        type="search"
                        maxlength="150"
                /></label>
                <label
                    >شناسه ثبت‌نام<input
                        v-model="filters.id"
                        name="learning_id"
                        inputmode="numeric"
                        maxlength="20"
                        dir="ltr"
                /></label>
                <label
                    >وضعیت ثبت‌نام<select
                        v-model="filters.status"
                        name="learning_status"
                    >
                        <option value="all">همه وضعیت‌ها</option>
                        <option value="active">فعال</option>
                        <option value="pending_payment">
                            در انتظار پرداخت
                        </option>
                        <option value="cancelled">لغوشده</option>
                        <option value="expired">پایان مهلت رزرو</option>
                    </select></label
                >
                <label
                    >منبع پوشش<select
                        v-model="filters.funding"
                        name="learning_funding"
                    >
                        <option value="all">همه ثبت‌نام‌ها</option>
                        <option value="personal">ثبت‌نام شخصی</option>
                        <option value="organization">با پوشش سازمان</option>
                    </select></label
                >
                <div class="button-row">
                    <button class="btn primary" :disabled="filters.processing">
                        جست‌وجو</button
                    ><button
                        type="button"
                        class="btn secondary"
                        data-clear-learning-filters
                        :disabled="filters.processing"
                        @click="clearFilters"
                    >
                        پاک‌کردن فیلترها
                    </button>
                </div>
                <p
                    v-for="(error, key) in filters.errors"
                    :key="key"
                    class="field-error"
                    role="alert"
                >
                    {{ error }}
                </p>
            </form>
            <p
                class="caption muted learning-directory-count"
                data-learning-directory-count
            >
                {{
                    pagination.total
                        ? pagination.from
                            ? `${fa(pagination.from)} تا ${fa(pagination.to)} از ${fa(pagination.total)} ثبت‌نام`
                            : `${fa(pagination.total)} ثبت‌نام در فهرست وجود دارد؛ این صفحه خالی است.`
                        : "موردی برای نمایش وجود ندارد."
                }}
            </p>
            <Link
                v-if="pagination.total && !pagination.from"
                :href="pagination.first_page_url"
                class="text-link"
                data-first-learning-page
                >بازگشت به صفحه اول این فهرست</Link
            >
        </section>
        <section class="glass panel-card">
            <Empty
                v-if="!enrollments.length"
                icon="BookOpen"
                :title="
                    pagination.total
                        ? 'این صفحه از فهرست خالی است'
                        : filtered
                          ? 'ثبت‌نامی با این شرایط پیدا نشد'
                          : 'اولین قدم هنوز در انتظار شماست'
                "
                :text="
                    pagination.total
                        ? 'به صفحه اول فهرست برگردید.'
                        : filtered
                          ? 'فیلترها را تغییر دهید یا پاک کنید.'
                          : 'با ثبت‌نام در یک دوره، مسیر یادگیری‌تان در این بخش شکل می‌گیرد.'
                "
                ><Link href="/courses" class="btn primary"
                    >مشاهده دوره‌ها<Icon name="ArrowLeft" :size="17" /></Link
            ></Empty>
            <article
                v-for="e in enrollments"
                :key="e.id"
                class="enrollment-row"
                :data-learning-row="e.id"
            >
                <div class="enrollment-summary">
                    <span class="course-mini"
                        ><Icon name="BookOpen" :size="30"
                    /></span>
                    <div class="grow">
                        <span
                            :class="[
                                'badge',
                                e.status === 'active' ? 'teal' : 'gold',
                            ]"
                            >{{ status[e.status] || e.status }}</span
                        >
                        <h2>{{ e.course.title }}</h2>
                        <p class="muted">{{ e.cohort.title }}</p>
                        <p v-if="e.organization_license" class="caption muted">
                            با پوشش
                            {{ e.organization_license.organization.name }}؛ بدون
                            بدهی شخصی این ثبت‌نام
                        </p>
                        <p
                            v-if="e.status === 'pending_payment'"
                            class="caption muted"
                        >
                            مبلغ دوره: {{ money(e.amount) }} تومان · مهلت
                            پرداخت:
                            {{
                                e.expires_at
                                    ? new Intl.DateTimeFormat("fa-IR", {
                                          hour: "2-digit",
                                          minute: "2-digit",
                                          timeZone: "Asia/Tehran",
                                      }).format(new Date(e.expires_at))
                                    : "—"
                            }}
                        </p>
                        <div
                            v-else-if="e.status === 'active'"
                            class="enrollment-progress"
                        >
                            <p class="caption muted">
                                {{
                                    new Intl.NumberFormat("fa-IR").format(
                                        progress[e.id]?.completed || 0,
                                    )
                                }}
                                از
                                {{
                                    new Intl.NumberFormat("fa-IR").format(
                                        progress[e.id]?.total || 0,
                                    )
                                }}
                                درس تکمیل شده
                            </p>
                            <progress
                                :value="progress[e.id]?.percent || 0"
                                max="100"
                                aria-label="پیشرفت دوره"
                            ></progress>
                        </div>
                    </div>
                </div>
                <div class="enrollment-actions">
                    <Link
                        v-if="e.status === 'active'"
                        :href="'/learning/' + e.id"
                        class="btn primary"
                        >ادامه یادگیری<Icon name="ArrowLeft" :size="17"
                    /></Link>
                    <Link
                        v-if="e.amount > 0"
                        href="/finance"
                        :class="[
                            'btn',
                            e.status === 'active' ? 'secondary' : 'primary',
                        ]"
                        >{{
                            e.status === "active"
                                ? "پرداخت‌ها و اقساط"
                                : "صورتحساب و تکمیل پرداخت"
                        }}<Icon name="ArrowLeft" :size="17"
                    /></Link>
                </div>
            </article>
        </section>
        <Pagination :page="pagination" />
    </Shell>
</template>

<style scoped>
.enrollment-row {
    display: block;
}
.enrollment-summary {
    display: flex;
    align-items: flex-start;
    gap: 16px;
    min-width: 0;
}
.enrollment-summary > .grow {
    min-width: 0;
}
.enrollment-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 16px;
}
.enrollment-actions:empty {
    display: none;
}
.enrollment-actions .btn {
    max-width: 100%;
    white-space: normal;
    text-align: center;
}

.learning-directory-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 16px;
}
.learning-directory-filters > * {
    min-width: 0;
}
.learning-directory-filters .button-row {
    align-self: end;
    flex-wrap: wrap;
}
.learning-directory-count {
    margin-top: 16px;
}
</style>
