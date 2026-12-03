<script setup>
import { computed, watch } from "vue";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Icon from "../Components/Icon.vue";
import Pagination from "../Components/Pagination.vue";
import Empty from "../Components/Empty.vue";
import NextConsultationCard from "../Components/NextConsultationCard.vue";
import { dateTime, providers } from "../dates";
const props = defineProps({
    role: String,
    enrollments: Array,
    stats: Object,
    courses: Array,
    filters: Object,
    pagination: Object,
    next_session: Object,
    next_consultation: Object,
    assignment_deadline: Object,
    next_submission_review: Object,
});
const coachFilters = useForm({ ...props.filters });
const coachFiltered = computed(() =>
    Object.entries(props.filters || {}).some(
        ([key, value]) =>
            value != null &&
            value !== "" &&
            !(key === "publication" && value === "all"),
    ),
);
watch(
    () => props.filters,
    (next) => {
        if (!next) return;
        coachFilters.defaults(next);
        Object.assign(coachFilters, next);
    },
);
function searchCoachCourses() {
    coachFilters.get("/coach", { preserveState: true, preserveScroll: true });
}
function clearCoachFilters() {
    router.get("/coach", {}, { preserveState: true, preserveScroll: true });
}
const page = usePage();
const labels = { student: "خانه", admin: "خانه مدیریت", coach: "خانه مربی" };
const fa = (n) => new Intl.NumberFormat("fa-IR").format(n);
const active = computed(() =>
    props.enrollments.filter((e) => e.status === "active"),
);
const activeCount = computed(() => props.stats.active || 0);
const pendingCount = computed(() => props.stats.pending || 0);
const steps = [
    ["Fingerprint", "خودشناسی شغلی", "خودتان را عمیق‌تر بشناسید", "teal"],
    ["Signpost", "تصمیم‌گیری شغلی", "گزینه‌ها را آگاهانه بسنجید", "gold"],
    ["RefreshCw", "بازنگری شغلی", "مسیرتان را دوباره مرور کنید", "navy"],
];
</script>
<template>
    <Head :title="labels[role]" /><Shell :title="labels[role]" :role="role">
        <section class="page-intro">
            <div>
                <span class="eyebrow">{{
                    role === "student"
                        ? "اینجا، شروع قدم بعدی شماست"
                        : "نمای کلی فضای کاری شما"
                }}</span>
                <h1>
                    {{ page.props.auth.user.name.split(" ")[0] }} عزیز، خوش
                    آمدید<span class="greeting-dot">.</span>
                </h1>
                <p class="muted">
                    {{
                        role === "student"
                            ? "هر قدم کوچک، می‌تواند مسیر تازه‌ای باز کند. امروز از کجا ادامه می‌دهیم؟"
                            : role === "coach"
                              ? "دوره‌های تخصیص‌یافته و کارهای آموزشی خود را از اینجا دنبال کنید."
                              : "وضعیت کاربران، دوره‌ها و سازمان‌ها را در یک نگاه ببینید."
                    }}
                </p>
            </div>
            <span class="small-chip"
                ><Icon name="Sparkles" :size="16" />مسیر رشد شما</span
            >
        </section>
        <template v-if="role === 'student'">
            <section class="welcome-card glass">
                <div class="welcome-copy">
                    <span class="section-kicker">قدم بعدی شما</span>
                    <h2>
                        {{
                            activeCount
                                ? "به مسیر یادگیری‌تان برگردید"
                                : pendingCount
                                  ? "ثبت‌نامتان را کامل کنید"
                                  : "یک شروع آگاهانه، یک مسیر تازه"
                        }}
                    </h2>
                    <p>
                        {{
                            activeCount
                                ? "دوره‌های شما آماده‌اند. مسیر یادگیری و وضعیت ثبت‌نامتان را ببینید."
                                : pendingCount
                                  ? "یک ثبت‌نام در انتظار پرداخت دارید. وضعیت آن را در یادگیری من بررسی کنید."
                                  : "برای شروع، دوره‌ها را ببینید و مسیری متناسب با نیاز امروزتان انتخاب کنید."
                        }}
                    </p>
                    <Link
                        :href="
                            activeCount || pendingCount
                                ? '/learning'
                                : '/courses'
                        "
                        class="btn primary"
                        >{{
                            activeCount
                                ? "رفتن به یادگیری من"
                                : pendingCount
                                  ? "مشاهده ثبت‌نام"
                                  : "کشف دوره‌ها"
                        }}<Icon name="ArrowLeft" :size="19" /></Link
                    ><span class="subtle-note"
                        ><Icon name="Leaf" :size="15" />با سرعت خودتان، در مسیر
                        خودتان</span
                    >
                </div>
                <div class="hero-art" aria-hidden="true">
                    <svg viewBox="0 0 330 260">
                        <defs>
                            <linearGradient
                                id="pathGradient"
                                x1="0"
                                y1="0"
                                x2="1"
                                y2="1"
                            >
                                <stop stop-color="#1abcad" />
                                <stop offset="1" stop-color="#e1b12c" />
                            </linearGradient>
                        </defs>
                        <ellipse
                            cx="165"
                            cy="230"
                            rx="110"
                            ry="10"
                            fill="currentColor"
                            opacity=".035"
                        />
                        <path
                            d="M60 225C260 235 60 130 185 130S275 60 230 25"
                            fill="none"
                            stroke="url(#pathGradient)"
                            stroke-width="42"
                            opacity=".13"
                        />
                        <path
                            d="M60 225C260 235 60 130 185 130S275 60 230 25"
                            fill="none"
                            stroke="url(#pathGradient)"
                            stroke-width="2"
                            stroke-dasharray="5 8"
                        />
                        <circle
                            cx="185"
                            cy="130"
                            r="35"
                            fill="var(--surface-raised)"
                            stroke="var(--line)"
                        />
                        <path
                            d="M174 140V119M174 127Q194 111 196 127Q185 139 174 127"
                            fill="none"
                            stroke="#1abcad"
                            stroke-width="3"
                        />
                        <circle cx="230" cy="25" r="8" fill="#e1b12c" />
                        <circle cx="60" cy="225" r="6" fill="#1abcad" /></svg
                    ><span class="art-label"
                        ><Icon name="Route" :size="17" />هر مسیر، با یک
                        قدم</span
                    >
                </div>
            </section>
            <div
                v-if="next_consultation || next_session || assignment_deadline"
                class="student-upcoming"
            >
                <NextConsultationCard
                    v-if="next_consultation"
                    :consultation="next_consultation"
                    :participant-name="next_consultation.coach_name"
                    data-student-next-consultation
                />
                <section
                    v-if="next_session"
                    class="glass panel-card"
                    data-student-next-session
                >
                    <div class="section-heading">
                        <h2>نزدیک‌ترین کلاس شما</h2>
                    </div>
                    <div class="simple-row">
                        <span class="row-icon teal"><Icon name="Video" /></span>
                        <div class="next-action-details">
                            <strong data-next-session-title>{{
                                next_session.title
                            }}</strong>
                            <small
                                >{{ next_session.course_title }} ·
                                {{ next_session.cohort_title }}</small
                            >
                            <small
                                >{{ dateTime(next_session.starts_at) }} تا
                                {{ dateTime(next_session.ends_at) }}</small
                            >
                            <small
                                >{{ providers[next_session.provider] }} ·
                                {{
                                    next_session.ongoing
                                        ? "در حال برگزاری"
                                        : "در برنامهٔ شما"
                                }}</small
                            >
                        </div>
                    </div>
                    <Link
                        :href="next_session.url"
                        class="btn secondary"
                        data-next-session-link
                        >مشاهده کلاس<Icon name="ArrowLeft" :size="17"
                    /></Link>
                </section>
                <section
                    v-if="assignment_deadline"
                    class="glass panel-card"
                    data-student-assignment-deadline
                >
                    <div class="section-heading">
                        <h2>نزدیک‌ترین پایان ارسال تمرین</h2>
                    </div>
                    <div class="simple-row">
                        <span class="row-icon gold"
                            ><Icon name="FileText"
                        /></span>
                        <div class="next-action-details">
                            <strong data-assignment-deadline-title>{{
                                assignment_deadline.title
                            }}</strong>
                            <small
                                >{{ assignment_deadline.course_title }} ·
                                {{ assignment_deadline.cohort_title }}</small
                            >
                            <small
                                >پایان ارسال:
                                {{
                                    dateTime(assignment_deadline.closes_at)
                                }}</small
                            >
                            <small>{{
                                assignment_deadline.revision_requested
                                    ? "نیازمند اصلاح پاسخ"
                                    : "تمرین منتشرشده"
                            }}</small>
                        </div>
                    </div>
                    <Link
                        :href="assignment_deadline.url"
                        class="btn secondary"
                        data-assignment-deadline-link
                        >مشاهده تمرین<Icon name="ArrowLeft" :size="17"
                    /></Link>
                </section>
            </div>
            <section class="stats-grid">
                <div class="stat-card glass">
                    <span class="stat-icon teal"><Icon name="BookOpen" /></span>
                    <div>
                        <strong data-student-active-count>{{
                            fa(activeCount)
                        }}</strong
                        ><span>دوره فعال</span>
                    </div>
                    <Link
                        href="/learning"
                        class="stat-arrow"
                        aria-label="مشاهده دوره‌های فعال"
                        ><Icon name="ArrowUpLeft" :size="18"
                    /></Link>
                </div>
                <div class="stat-card glass">
                    <span class="stat-icon gold"><Icon name="Clock3" /></span>
                    <div>
                        <strong data-student-pending-count>{{
                            fa(pendingCount)
                        }}</strong
                        ><span>ثبت‌نام در انتظار پرداخت</span>
                    </div>
                </div>
                <div class="stat-card glass">
                    <span class="stat-icon navy"><Icon name="Compass" /></span>
                    <div>
                        <strong data-student-total-count>{{
                            fa(stats.courses)
                        }}</strong
                        ><span>کل ثبت‌نام‌ها</span>
                    </div>
                </div>
            </section>
            <div class="section-heading">
                <h2>مسیر شما در کاردرست</h2>
                <span class="muted caption">سه مرحله، یک مسیر پیوسته</span>
            </div>
            <section class="journey-grid">
                <article
                    v-for="(step, i) in steps"
                    :key="step[1]"
                    class="journey-card glass"
                >
                    <span class="step-index">۰{{ i + 1 }}</span
                    ><span :class="['journey-icon', step[3]]"
                        ><Icon :name="step[0]" :size="25"
                    /></span>
                    <h3>{{ step[1] }}</h3>
                    <p>{{ step[2] }}</p>
                    <span class="journey-line" :class="step[3]"></span>
                </article>
            </section>
            <div class="lower-grid">
                <section class="glass panel-card">
                    <div class="section-heading">
                        <h2>یادگیری من</h2>
                        <Link href="/learning" class="text-link"
                            >مشاهده همه <Icon name="ChevronLeft" :size="15"
                        /></Link>
                    </div>
                    <Empty
                        v-if="!activeCount"
                        icon="BookOpen"
                        title="جای اولین دوره شما اینجاست"
                        text="پس از ثبت‌نام، دوره‌هایتان را همین‌جا پیدا می‌کنید."
                        ><Link href="/courses" class="btn secondary"
                            >دیدن دوره‌ها<Icon
                                name="ArrowLeft"
                                :size="17" /></Link></Empty
                    ><Link
                        v-for="e in active.slice(0, 3)"
                        :key="e.id"
                        :href="'/learning/' + e.id"
                        :data-student-course-preview="e.id"
                        class="simple-row"
                        ><span class="row-icon teal"
                            ><Icon name="BookOpen"
                        /></span>
                        <div>
                            <strong>{{ e.course.title }}</strong
                            ><small>{{ e.cohort.title }}</small>
                        </div>
                        <Icon name="ChevronLeft" :size="18"
                    /></Link>
                </section>
                <aside class="glass reflection-card">
                    <span class="reflection-symbol">“</span
                    ><span class="eyebrow">مکث کوتاه</span>
                    <h2>چه چیزی در کار،<br />به شما انرژی می‌دهد؟</h2>
                    <p>
                        گاهی یک سؤال ساده، شروع شناختی تازه است. برای فکر کردن
                        به مسیرتان، به خودتان فرصت بدهید.
                    </p>
                    <span class="reflection-bottom"
                        ><Icon name="Sprout" :size="19" />مسیر هرکس، شبیه خودش
                        است.</span
                    >
                </aside>
            </div>
        </template>
        <template v-else-if="role === 'admin'"
            ><section class="stats-grid four">
                <Link
                    v-for="[key, label, icon, url] in [
                        ['users', 'کاربر', 'Users', 'users'],
                        ['courses', 'دوره', 'BookOpen', 'courses'],
                        [
                            'organizations',
                            'سازمان',
                            'Building2',
                            'organizations',
                        ],
                        [
                            'enrollments',
                            'ثبت‌نام فعال',
                            'GraduationCap',
                            'courses',
                        ],
                    ]"
                    :key="key"
                    :href="'/admin/' + url"
                    class="stat-card glass"
                    ><span class="stat-icon teal"><Icon :name="icon" /></span>
                    <div>
                        <strong>{{ fa(stats[key]) }}</strong
                        ><span>{{ label }}</span>
                    </div>
                    <Icon name="ArrowUpLeft" class="stat-arrow" :size="18"
                /></Link>
            </section>
            <section class="glass panel-card">
                <div class="section-heading">
                    <h2>مدیریت فضای آموزشی</h2>
                    <span class="small-chip">داده‌های واقعی پلتفرم</span>
                </div>
                <div class="admin-quick-grid">
                    <Link
                        v-for="[url, icon, title, text] in [
                            [
                                'courses',
                                'BookOpen',
                                'دوره‌ها',
                                'ساخت دوره و نوبت برگزاری',
                            ],
                            [
                                'users',
                                'Users',
                                'کاربران',
                                'مشاهده حساب‌ها و نقش‌ها',
                            ],
                            [
                                'organizations',
                                'Building2',
                                'دانشگاه‌ها و شرکت‌ها',
                                'ساخت سازمان و تعیین مدیر',
                            ],
                            [
                                'activity',
                                'History',
                                'سابقه فعالیت',
                                'پیگیری رویدادهای حساب و ثبت‌نام',
                            ],
                        ]"
                        :key="url"
                        :href="'/admin/' + url"
                        class="quick-card"
                        ><Icon :name="icon" :size="27" />
                        <h3>{{ title }}</h3>
                        <p>{{ text }}</p>
                        <Icon name="ArrowLeft" :size="18"
                    /></Link>
                </div></section
        ></template>
        <template v-else>
            <div v-if="next_submission_review" class="student-upcoming">
                <article
                    class="glass next-review"
                    data-coach-next-submission-review
                >
                    <span class="eyebrow"
                        ><Icon name="FileText" :size="18" />پاسخ منتظر
                        بررسی</span
                    >
                    <h2>{{ next_submission_review.title }}</h2>
                    <p class="muted caption">
                        {{ next_submission_review.course_title }} ·
                        {{ next_submission_review.cohort_title }}
                    </p>
                    <p>
                        {{ next_submission_review.student_name }} · پاسخ
                        {{ fa(next_submission_review.version) }}
                    </p>
                    <p class="muted caption">
                        ثبت پاسخ:
                        {{ dateTime(next_submission_review.submitted_at) }}
                    </p>
                    <Link
                        :href="next_submission_review.url"
                        class="btn secondary"
                        data-coach-next-submission-link
                        >بررسی پاسخ<Icon name="ArrowLeft" :size="18"
                    /></Link>
                </article>
            </div>
            <div v-if="next_consultation" class="student-upcoming">
                <NextConsultationCard
                    :consultation="next_consultation"
                    :participant-name="next_consultation.student_name"
                    data-coach-next-consultation
                />
            </div>
            <section class="glass panel-card">
                <div class="section-heading">
                    <h2>دوره‌های تخصیص‌یافته به شما</h2>
                    <span class="small-chip" data-coach-assigned-count
                        >{{ fa(stats.courses) }} دوره</span
                    >
                </div>
                <form
                    class="coach-directory-filters"
                    data-coach-course-filters
                    @submit.prevent="searchCoachCourses"
                >
                    <label
                        >بخشی از عنوان دوره<input
                            v-model="coachFilters.q"
                            name="coach_q"
                            type="search"
                            maxlength="150"
                    /></label>
                    <label
                        >شناسه دوره<input
                            v-model="coachFilters.id"
                            name="coach_id_filter"
                            inputmode="numeric"
                            maxlength="20"
                            dir="ltr"
                    /></label>
                    <label
                        >مرحله<select
                            v-model="coachFilters.stage"
                            name="coach_stage"
                        >
                            <option value="">همه مراحل</option>
                            <option value="1">مرحله اول</option>
                            <option value="2">مرحله دوم</option>
                            <option value="3">مرحله سوم</option>
                        </select></label
                    >
                    <label
                        >انتشار<select
                            v-model="coachFilters.publication"
                            name="coach_publication"
                        >
                            <option value="all">همه دوره‌ها</option>
                            <option value="published">منتشرشده</option>
                            <option value="draft">پیش‌نویس</option>
                        </select></label
                    >
                    <div class="button-row">
                        <button
                            class="btn primary"
                            :disabled="coachFilters.processing"
                        >
                            جست‌وجو</button
                        ><button
                            class="btn secondary"
                            type="button"
                            data-clear-coach-filters
                            :disabled="coachFilters.processing"
                            @click="clearCoachFilters"
                        >
                            پاک‌کردن فیلترها
                        </button>
                    </div>
                    <p
                        v-for="(error, key) in coachFilters.errors"
                        :key="key"
                        class="field-error"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                </form>
                <p
                    class="caption muted coach-directory-count"
                    data-coach-directory-count
                >
                    {{
                        pagination.total
                            ? pagination.from
                                ? `${fa(pagination.from)} تا ${fa(pagination.to)} از ${fa(pagination.total)} دوره`
                                : `${fa(pagination.total)} دوره در فهرست وجود دارد؛ این صفحه خالی است.`
                            : "موردی برای نمایش وجود ندارد."
                    }}
                </p>
                <Link
                    v-if="pagination.total && !pagination.from"
                    :href="pagination.first_page_url"
                    class="text-link"
                    data-first-coach-page
                    >بازگشت به صفحه اول این فهرست</Link
                >
                <Empty
                    v-if="!courses.length"
                    icon="Presentation"
                    :title="
                        pagination.total
                            ? 'این صفحه از فهرست خالی است'
                            : coachFiltered
                              ? 'دوره‌ای با این شرایط پیدا نشد'
                              : 'هنوز دوره‌ای به شما اختصاص داده نشده'
                    "
                    :text="
                        pagination.total
                            ? 'به صفحه اول فهرست برگردید.'
                            : coachFiltered
                              ? 'فیلترها را تغییر دهید یا پاک کنید.'
                              : 'پس از تخصیص دوره توسط مدیریت، اطلاعات آن در این بخش نمایش داده می‌شود.'
                    "
                />
                <div
                    v-for="course in courses"
                    :key="course.id"
                    class="simple-row coach-course-row"
                    :data-coach-course-row="course.id"
                >
                    <Icon name="BookOpen" />
                    <div class="grow">
                        <Link
                            :href="'/teaching/' + course.id"
                            class="text-link coach-course-title"
                            ><strong>{{ course.title }}</strong
                            ><Icon name="ChevronLeft" :size="16"
                        /></Link>
                        <div class="coach-course-meta">
                            <span class="badge"
                                >مرحله {{ fa(course.stage) }}</span
                            ><span
                                class="badge"
                                :class="course.is_published ? 'teal' : 'gold'"
                                >{{
                                    course.is_published
                                        ? "منتشرشده"
                                        : "پیش‌نویس"
                                }}</span
                            >
                        </div>
                    </div>
                </div>
            </section>
            <Pagination :page="pagination"
        /></template>
    </Shell>
</template>

<style scoped>
.student-upcoming {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr));
    gap: 24px;
    margin-bottom: 24px;
}
.student-upcoming > section {
    margin-bottom: 0;
}

.next-action-details {
    min-width: 0;
    overflow-wrap: anywhere;
}
.student-upcoming .row-icon {
    flex-shrink: 0;
}

.coach-directory-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 16px;
}
.coach-directory-filters > * {
    min-width: 0;
}
.coach-directory-filters .button-row {
    align-self: end;
    flex-wrap: wrap;
}
.coach-directory-count {
    margin: 16px 0;
}
.coach-course-row {
    align-items: flex-start;
}
.coach-course-row > svg,
.coach-course-title > svg {
    flex-shrink: 0;
}
.coach-course-title {
    align-items: flex-start;
}
.coach-course-title strong {
    overflow-wrap: anywhere;
}
.coach-course-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}

.next-review {
    min-width: 0;
    padding: 1.5rem;
    overflow-wrap: anywhere;
}
.next-review h2 {
    margin: 0.75rem 0;
}
.next-review .eyebrow {
    display: flex;
    gap: 0.5rem;
    align-items: center;
}
.next-review .eyebrow :deep(svg) {
    flex-shrink: 0;
}
</style>
