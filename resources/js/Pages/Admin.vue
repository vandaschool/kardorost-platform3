<script setup>
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import Shell from "../Layouts/Shell.vue";
import Icon from "../Components/Icon.vue";
import Empty from "../Components/Empty.vue";
import CourseBenefitEditor from "../Components/CourseBenefitEditor.vue";
import BillingPlanEditor from "../Components/BillingPlanEditor.vue";
import CourseCoachEditor from "../Components/CourseCoachEditor.vue";
import Pagination from "../Components/Pagination.vue";
const props = defineProps({
    section: String,
    courses: Array,
    organizations: Array,
    coaches: Array,
    filters: Object,
    pagination: Object,
});
const labels = {
    courses: "مدیریت دوره‌ها",
    organizations: "دانشگاه‌ها و شرکت‌ها",
};
const directoryPath = computed(() =>
    props.section === "courses" ? "/admin/courses" : "/admin/organizations",
);
const filters = useForm({ ...props.filters });
const filtered = computed(() =>
    Object.entries(props.filters || {}).some(
        ([key, value]) =>
            value != null &&
            value !== "" &&
            !(
                ["publication", "assignment", "type", "status"].includes(key) &&
                value === "all"
            ),
    ),
);
const missingCoachFilter = computed(
    () =>
        filters.coach_id &&
        !props.coaches.some(
            (coach) => String(coach.id) === String(filters.coach_id),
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
    filters.get(directoryPath.value, {
        preserveState: true,
        preserveScroll: true,
    });
}
function clearFilters() {
    router.get(
        directoryPath.value,
        {},
        { preserveState: true, preserveScroll: true },
    );
}
const open = ref(false);
const course = useForm({
    request_key: crypto.randomUUID(),
    reviewed: false,
    title: "",
    description: "",
    stage: 1,
    price: 0,
    capacity: 25,
    format: "hybrid",
    is_published: false,
});
watch(
    () => [
        course.title,
        course.description,
        course.stage,
        course.price,
        course.capacity,
        course.format,
        course.is_published,
    ],
    () => {
        course.reviewed = false;
    },
);
const org = useForm({
    name: "",
    type: "university",
    phone: "",
    request_key: crypto.randomUUID(),
    reviewed: false,
});
watch(
    () => [org.name, org.type, org.phone],
    () => {
        org.reviewed = false;
    },
);
function save() {
    const form = props.section === "courses" ? course : org;
    form.post(
        props.section === "courses" ? "/admin/courses" : "/admin/organizations",
        {
            onSuccess: () => {
                open.value = false;
                form.reset();
                form.request_key = crypto.randomUUID();
                if (filtered.value || props.pagination.current_page > 1) {
                    router.get(
                        directoryPath.value,
                        {},
                        { preserveState: true },
                    );
                }
            },
        },
    );
}
const fa = (n) => new Intl.NumberFormat("fa-IR").format(n);
</script>
<template>
    <Head :title="labels[section]" /><Shell
        :title="labels[section]"
        role="admin"
        ><section class="page-intro">
            <div>
                <span class="eyebrow">مدیریت کاردرست</span>
                <h1>{{ labels[section] }}</h1>
                <p class="muted">
                    {{
                        section === "courses"
                            ? "دوره، شیوه برگزاری و ظرفیت ثبت‌نام را مشخص کنید."
                            : "دانشگاه‌ها و شرکت‌ها را با مدیر مستقل تعریف کنید."
                    }}
                </p>
            </div>
            <button
                v-if="['courses', 'organizations'].includes(section)"
                @click="open = !open"
                class="btn primary"
                :aria-expanded="open"
            >
                <Icon :name="open ? 'X' : 'Plus'" :size="18" />{{
                    open
                        ? "بستن فرم"
                        : section === "courses"
                          ? "دوره جدید"
                          : "سازمان جدید"
                }}
            </button>
        </section>
        <section class="glass panel-card">
            <form
                class="admin-directory-filters"
                data-admin-directory-filters
                @submit.prevent="search"
            >
                <label
                    >{{
                        section === "courses"
                            ? "بخشی از عنوان دوره"
                            : "بخشی از نام سازمان"
                    }}<input
                        v-model="filters.q"
                        name="directory_q"
                        type="search"
                        maxlength="150"
                /></label>
                <label
                    >{{ section === "courses" ? "شناسه دوره" : "شناسه سازمان"
                    }}<input
                        v-model="filters.id"
                        name="directory_id"
                        inputmode="numeric"
                        maxlength="20"
                        dir="ltr"
                /></label>
                <template v-if="section === 'courses'">
                    <label
                        >مرحله<select
                            v-model="filters.stage"
                            name="directory_stage"
                        >
                            <option value="">همه مراحل</option>
                            <option value="1">مرحله اول</option>
                            <option value="2">مرحله دوم</option>
                            <option value="3">مرحله سوم</option>
                        </select></label
                    >
                    <label
                        >انتشار<select
                            v-model="filters.publication"
                            name="directory_publication"
                        >
                            <option value="all">همه دوره‌ها</option>
                            <option value="published">منتشرشده</option>
                            <option value="draft">پیش‌نویس</option>
                        </select></label
                    >
                    <label
                        >تعیین مربی<select
                            v-model="filters.assignment"
                            name="directory_assignment"
                        >
                            <option value="all">همه وضعیت‌ها</option>
                            <option value="assigned">دارای انتخاب مربی</option>
                            <option value="unassigned">بدون مربی</option>
                            <option value="unavailable">
                                مربی غیرفعال یا فاقد نقش
                            </option>
                        </select></label
                    >
                    <label
                        >مربی<select
                            v-model="filters.coach_id"
                            name="directory_coach_id"
                        >
                            <option value="">همه مربی‌ها</option>
                            <option
                                v-if="missingCoachFilter"
                                :value="String(filters.coach_id)"
                            >
                                انتخاب قبلی · شناسه {{ fa(filters.coach_id) }}
                            </option>
                            <option
                                v-for="coach in coaches"
                                :key="coach.id"
                                :value="String(coach.id)"
                            >
                                {{ coach.name }}
                            </option>
                        </select></label
                    >
                </template>
                <template v-else>
                    <label
                        >نوع سازمان<select
                            v-model="filters.type"
                            name="directory_type"
                        >
                            <option value="all">همه سازمان‌ها</option>
                            <option value="university">دانشگاه</option>
                            <option value="company">شرکت</option>
                        </select></label
                    >
                    <label
                        >وضعیت<select
                            v-model="filters.status"
                            name="directory_status"
                        >
                            <option value="all">همه وضعیت‌ها</option>
                            <option value="active">فعال</option>
                            <option value="suspended">معلق</option>
                        </select></label
                    >
                </template>
                <div class="button-row directory-actions">
                    <button class="btn primary" :disabled="filters.processing">
                        جست‌وجو</button
                    ><button
                        type="button"
                        class="btn secondary"
                        data-clear-directory-filters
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
            <p class="caption muted directory-count" data-directory-count>
                {{
                    pagination.total
                        ? pagination.from
                            ? `${fa(pagination.from)} تا ${fa(pagination.to)} از ${fa(pagination.total)} مورد`
                            : `${fa(pagination.total)} مورد در فهرست وجود دارد؛ این صفحه خالی است.`
                        : "موردی برای نمایش وجود ندارد."
                }}
            </p>
            <Link
                v-if="pagination.total && !pagination.from"
                :href="pagination.first_page_url"
                preserve-state
                class="text-link"
                >بازگشت به صفحه اول این فهرست</Link
            >
        </section>
        <section v-if="open" class="glass panel-card">
            <h2>
                {{
                    section === "courses"
                        ? "ساخت دوره و نوبت اول"
                        : "ساخت سازمان"
                }}
            </h2>
            <form
                @submit.prevent="save"
                class="form-grid"
                v-if="section === 'courses'"
                data-course-create
            >
                <input
                    type="hidden"
                    name="request_key"
                    :value="course.request_key"
                />
                <label
                    >عنوان دوره<input
                        v-model="course.title"
                        name="course_create_title"
                        minlength="3"
                        required
                        maxlength="150" /></label
                ><label
                    >مرحله<select
                        v-model="course.stage"
                        name="course_create_stage"
                    >
                        <option :value="1">خودشناسی شغلی</option>
                        <option :value="2">تصمیم‌گیری شغلی</option>
                        <option :value="3">بازنگری شغلی</option>
                    </select></label
                ><label class="span-all"
                    >توضیح دوره<textarea
                        v-model="course.description"
                        name="course_create_description"
                        minlength="3"
                        required
                        maxlength="5000"
                        rows="3"
                    ></textarea></label
                ><label
                    >قیمت (تومان)<input
                        type="number"
                        v-model="course.price"
                        name="course_create_price"
                        min="0"
                        max="1000000000"
                        required /></label
                ><label
                    >ظرفیت نوبت اول<input
                        type="number"
                        v-model="course.capacity"
                        name="course_create_capacity"
                        min="1"
                        max="10000"
                        required /></label
                ><label
                    >شیوه برگزاری<select
                        v-model="course.format"
                        name="course_create_format"
                    >
                        <option value="hybrid">ترکیبی</option>
                        <option value="live">زنده</option>
                        <option value="recorded">ضبط‌شده</option>
                    </select></label
                ><label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="course.is_published"
                        name="course_create_is_published"
                    />انتشار و بازکردن ثبت‌نام</label
                >
                <label class="check-label span-all"
                    ><input
                        type="checkbox"
                        name="course_create_reviewed"
                        v-model="course.reviewed"
                    />مشخصات دوره، قیمت به تومان و ظرفیت نوبت اول را بررسی و
                    ایجاد آن‌ها را تأیید می‌کنم.</label
                >
                <div class="span-all">
                    <p
                        v-for="(e, k) in course.errors"
                        :key="k"
                        class="field-error"
                        role="alert"
                    >
                        {{ e }}
                    </p>
                    <button
                        class="btn primary"
                        :disabled="course.processing || !course.reviewed"
                    >
                        ساخت دوره<Icon name="Check" :size="17" />
                    </button>
                </div>
            </form>
            <form
                v-else
                @submit.prevent="save"
                class="form-grid"
                data-organization-create
            >
                <input
                    type="hidden"
                    name="request_key"
                    :value="org.request_key"
                />
                <label
                    >نام مجموعه<input
                        v-model="org.name"
                        name="organization_create_name"
                        minlength="3"
                        required
                        maxlength="150" /></label
                ><label
                    >نوع مجموعه<select
                        v-model="org.type"
                        name="organization_create_type"
                    >
                        <option value="university">دانشگاه</option>
                        <option value="company">شرکت</option>
                    </select></label
                ><label
                    >شماره موبایل مدیر<input
                        v-model="org.phone"
                        name="organization_create_phone"
                        type="tel"
                        dir="ltr"
                        required
                /></label>
                <p class="muted caption">
                    مدیر باید ابتدا با شماره خودش ثبت‌نام کند. نقش سازمان به
                    همان حساب اضافه می‌شود.
                </p>
                <label class="check-label span-all"
                    ><input
                        type="checkbox"
                        name="organization_create_reviewed"
                        v-model="org.reviewed"
                    />نام، نوع و شماره مدیر همین سازمان را بررسی و ایجاد آن را
                    تأیید می‌کنم.</label
                >
                <div class="span-all">
                    <p
                        v-for="(e, k) in org.errors"
                        :key="k"
                        class="field-error"
                        role="alert"
                    >
                        {{ e }}
                    </p>
                    <button
                        class="btn primary"
                        :disabled="org.processing || !org.reviewed"
                    >
                        ساخت سازمان<Icon name="Check" :size="17" />
                    </button>
                </div>
            </form>
        </section>
        <section class="glass panel-card">
            <template v-if="section === 'courses'"
                ><Empty
                    v-if="!courses.length"
                    icon="BookOpen"
                    :title="
                        pagination.total
                            ? 'این صفحه از فهرست خالی است'
                            : filtered
                              ? 'دوره‌ای با این شرایط پیدا نشد'
                              : 'هنوز دوره‌ای ساخته نشده'
                    "
                    :text="
                        pagination.total
                            ? 'به صفحه اول فهرست برگردید.'
                            : filtered
                              ? 'فیلترها را تغییر دهید یا پاک کنید.'
                              : 'از دکمه دوره جدید، اولین دوره را تعریف کنید.'
                    " />
                <div
                    v-for="c in courses"
                    :key="c.id"
                    class="simple-row admin-course-row"
                    data-admin-course-row
                >
                    <div class="admin-course-summary">
                        <span class="row-icon teal"
                            ><Icon name="BookOpen"
                        /></span>
                        <div class="grow">
                            <Link :href="'/teaching/' + c.id"
                                ><strong>{{ c.title }}</strong></Link
                            >
                            <div class="admin-course-meta">
                                <small
                                    >{{ fa(c.price / 10) }} تومان ·
                                    {{ fa(c.cohorts.length) }} نوبت</small
                                >
                                <span
                                    class="badge"
                                    :class="c.is_published ? 'teal' : 'gold'"
                                    >{{
                                        c.is_published ? "منتشرشده" : "پیش‌نویس"
                                    }}</span
                                >
                            </div>
                        </div>
                    </div>
                    <div class="admin-course-tools">
                        <div class="button-row">
                            <Link
                                :href="'/admin/courses/' + c.id + '/cohorts'"
                                class="text-link"
                                data-course-cohorts
                                >نوبت‌های برگزاری</Link
                            >
                            <Link
                                :href="'/admin/courses/' + c.id + '/edit'"
                                class="text-link"
                                data-course-catalog-edit
                                >مشخصات و انتشار</Link
                            >
                            <Link :href="'/teaching/' + c.id" class="text-link"
                                >مدیریت آموزش<Icon
                                    name="ChevronLeft"
                                    :size="15"
                            /></Link>
                        </div>
                    </div>
                    <CourseCoachEditor :course="c" :coaches="coaches" />
                    <BillingPlanEditor
                        v-for="cohort in c.cohorts"
                        :key="cohort.id"
                        :cohort="cohort"
                        :course-price="c.price"
                    />
                    <CourseBenefitEditor
                        v-for="cohort in c.cohorts"
                        :key="'benefit-' + cohort.id"
                        :cohort="cohort"
                        :coaches="coaches"
                        :course-price="c.price"
                    /></div
            ></template>
            <template v-else-if="section === 'organizations'"
                ><Empty
                    v-if="!organizations.length"
                    icon="Building2"
                    :title="
                        pagination.total
                            ? 'این صفحه از فهرست خالی است'
                            : filtered
                              ? 'سازمانی با این شرایط پیدا نشد'
                              : 'هنوز سازمانی تعریف نشده'
                    "
                    :text="
                        pagination.total
                            ? 'به صفحه اول فهرست برگردید.'
                            : filtered
                              ? 'فیلترها را تغییر دهید یا پاک کنید.'
                              : 'دانشگاه یا شرکت را با مدیر مشخص اضافه کنید.'
                    "
                />
                <div
                    v-for="o in organizations"
                    :key="o.id"
                    class="simple-row"
                    :data-admin-organization-row="o.id"
                    style="flex-wrap: wrap"
                >
                    <span class="row-icon gold"><Icon name="Building2" /></span>
                    <div class="grow">
                        <strong>{{ o.name }}</strong
                        ><small
                            >{{
                                o.type === "university" ? "دانشگاه" : "شرکت"
                            }}
                            · {{ fa(o.members_count) }} عضو</small
                        >
                    </div>
                    <Link
                        :href="'/admin/organizations/' + o.id + '/edit'"
                        class="text-link"
                        data-organization-management-edit
                        >مشخصات و وضعیت</Link
                    >
                    <span
                        class="badge"
                        :class="o.status === 'active' ? 'teal' : 'gold'"
                        >{{ o.status === "active" ? "فعال" : "معلق" }}</span
                    >
                </div></template
            >
        </section>
        <Pagination :page="pagination" preserve-state />
    </Shell>
</template>

<style scoped>
.admin-directory-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 18px;
}
.admin-directory-filters label {
    min-width: 0;
}
.directory-actions {
    align-self: end;
}
.directory-count {
    margin-top: 18px;
}

.admin-course-row {
    display: block;
}
.admin-course-summary {
    display: flex;
    align-items: flex-start;
    gap: 12px;
}
.admin-course-summary .grow {
    min-width: 0;
    overflow-wrap: anywhere;
}
.admin-course-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.65rem;
}
.admin-course-tools {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.75rem;
    margin-block: 1rem;
}
</style>
