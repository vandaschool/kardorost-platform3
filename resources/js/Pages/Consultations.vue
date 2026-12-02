<script setup>
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import { computed, nextTick, watch } from "vue";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import JalaliDateInput from "../Components/JalaliDateInput.vue";
import ConsultationAction from "../Components/ConsultationAction.vue";
import ConsultationRequestAction from "../Components/ConsultationRequestAction.vue";
import ConsultationSlotCard from "../Components/ConsultationSlotCard.vue";
import { money, dateOnly } from "../finance";
import { dateTime } from "../dates";
const props = defineProps({
    role: String,
    focused_booking_id: { type: Number, default: null },
    mentor_filter: { type: Object, default: null },
    coordination_filter: { type: Object, default: null },
    grants: { type: Array, default: () => [] },
    slots: Object,
    bookings: Object,
    requests: Object,
    coaches: Array,
    gateway_enabled: Boolean,
});
const page = usePage();
const focusedBooking = computed(() =>
    props.focused_booking_id ? String(props.focused_booking_id) : null,
);
const clearFocusUrl = computed(() => {
    const url = new URL(page.url, "http://localhost");
    url.searchParams.delete("focus");
    url.searchParams.delete("bookings_page");
    return url.pathname + url.search;
});
watch(
    focusedBooking,
    async (id) => {
        if (!id) return;
        await nextTick();
        requestAnimationFrame(() => {
            document
                .getElementById("consultation-" + id)
                ?.scrollIntoView({ block: "center" });
        });
    },
    { immediate: true, flush: "post" },
);
const request = useForm({
    topic: "",
    availability: "",
    grant_id: "",
    mentor: props.mentor_filter?.slug || "",
});
const requestGrants = computed(() =>
    props.mentor_filter
        ? props.grants.filter(
              (grant) => grant.coach_id === props.mentor_filter.coach_id,
          )
        : props.grants,
);
const slot = useForm({
    coach_id: props.role === "coach" ? page.props.auth.user.id : "",
    date: "",
    time: "",
    minutes: 60,
    provider: "meet",
    meeting_url: "",
    free_confirmation: false,
    price: 0,
    price_confirmation: false,
});
const labels = {
    confirmed: "رزروشده",
    pending_payment: "منتظر پرداخت",
    expired: "مهلت رزرو تمام شد",
    cancelled: "لغوشده",
    completed: "برگزارشده",
    no_show: "عدم حضور",
    pending: "منتظر هماهنگی",
    scheduled: "زمان تعیین شد",
    declined: "بسته‌شده",
    withdrawn: "انصراف",
};
</script>
<template>
    <Head title="مشاوره" /><Shell title="مشاوره" :role="role">
        <section class="page-intro">
            <div>
                <span class="eyebrow">گفت‌وگو برای قدم بعد</span>
                <h1>مشاوره</h1>
                <p class="muted">
                    زمان‌ها به وقت تهران هستند. تعرفه هر جلسه پیش از رزرو نمایش
                    داده می‌شود.
                </p>
            </div>
        </section>
        <Link
            v-if="role === 'student'"
            href="/consultation-grants"
            class="text-link"
            >مانده و شرایط سهمیه‌های مشاوره</Link
        >
        <div v-if="role === 'student'" class="panel glass consultation-card">
            <h2>
                {{
                    mentor_filter
                        ? `هماهنگی با ${mentor_filter.display_name}`
                        : "برای انتخاب زمان کمک می‌خواهید؟"
                }}
            </h2>
            <p v-if="mentor_filter" class="muted">
                این درخواست فقط برای همین مربی ثبت می‌شود؛ ادمین پس از هماهنگی،
                زمان همان مربی را برای شما رزرو می‌کند.
            </p>
            <p v-else class="muted">
                موضوع و زمان‌های مناسب خود را بنویسید؛ ادمین پس از هماهنگی، جلسه
                را در همین صفحه ثبت می‌کند.
            </p>
            <form
                data-coordination-request
                @submit.prevent="
                    request.post('/consultations/requests', {
                        preserveScroll: true,
                        onSuccess: () => request.reset(),
                    })
                "
                class="stack-form"
            >
                <label
                    >موضوع مشاوره<textarea
                        v-model="request.topic"
                        name="request_topic"
                        :disabled="request.processing"
                        minlength="3"
                        maxlength="3000"
                        required
                    ></textarea></label
                ><label
                    >روزها و ساعت‌های مناسب شما<textarea
                        v-model="request.availability"
                        name="request_availability"
                        :disabled="request.processing"
                        minlength="3"
                        maxlength="1500"
                        required
                    ></textarea></label
                ><label v-if="requestGrants.length"
                    >سهمیه مورد نظر برای هماهنگی<select
                        v-model="request.grant_id"
                        name="request_grant"
                        :disabled="request.processing"
                    >
                        <option value="">
                            بدون مصرف پکیج؛ هماهنگی با تعرفه جلسه
                        </option>
                        <option
                            v-for="g in requestGrants"
                            :key="g.id"
                            :value="g.id"
                        >
                            {{ g.title }} · {{ g.coach_name }} ·
                            {{ g.session_minutes }} دقیقه · تا
                            {{ dateOnly(g.valid_until) }}
                        </option>
                    </select></label
                >
                <p v-if="request.grant_id" class="muted">
                    ثبت درخواست سهمیه را نگه نمی‌دارد؛ مانده و اعتبار هنگام
                    تعیین زمان دوباره بررسی می‌شوند.
                </p>
                <button class="btn primary" :disabled="request.processing">
                    {{
                        mentor_filter
                            ? "درخواست هماهنگی با این مربی"
                            : "درخواست هماهنگی"
                    }}
                </button>
            </form>
        </div>
        <details
            v-else-if="role !== 'student'"
            class="panel glass consultation-card"
        >
            <summary>تعریف زمان مشاوره</summary>
            <form
                @submit.prevent="
                    slot.post('/consultations/slots', {
                        preserveScroll: true,
                        onSuccess: () => {
                            slot.date = '';
                            slot.time = '';
                            slot.meeting_url = '';
                            slot.free_confirmation = false;
                        },
                    })
                "
                class="stack-form"
            >
                <label v-if="role === 'admin'"
                    >مربی<select v-model="slot.coach_id" required>
                        <option value="" disabled>انتخاب مربی</option>
                        <option v-for="c in coaches" :key="c.id" :value="c.id">
                            {{ c.name }}
                        </option>
                    </select></label
                ><JalaliDateInput
                    v-model="slot.date"
                    label="تاریخ جلسه"
                    required
                /><label
                    >شروع به وقت تهران<input
                        type="time"
                        v-model="slot.time"
                        required /></label
                ><label
                    >مدت (دقیقه)<input
                        type="number"
                        v-model="slot.minutes"
                        name="minutes"
                        min="15"
                        max="180"
                        required /></label
                ><label
                    >بستر جلسه<select v-model="slot.provider">
                        <option value="meet">گوگل میت</option>
                        <option value="skyroom">اسکای‌روم</option>
                        <option value="zoom">زوم</option>
                    </select></label
                ><label
                    >لینک جلسه (قابل تکمیل تا قبل از جلسه)<input
                        type="url"
                        v-model="slot.meeting_url"
                        dir="ltr"
                        maxlength="2000" /></label
                ><label v-if="role === 'admin'"
                    >تعرفه جلسه (تومان؛ صفر برای رایگان)<input
                        v-model="slot.price"
                        name="price"
                        type="number"
                        min="0"
                        max="100000000"
                        required /></label
                ><label v-if="Number(slot.price) > 0" class="checkbox-label"
                    ><input
                        v-model="slot.price_confirmation"
                        type="checkbox"
                        required
                    />تعرفه نمایش‌داده‌شده را تأیید می‌کنم.</label
                ><label v-else class="checkbox-label"
                    ><input
                        type="checkbox"
                        v-model="slot.free_confirmation"
                        required
                    />این زمان را به صورت رایگان ارائه می‌کنم.</label
                ><button class="btn primary" :disabled="slot.processing">
                    انتشار زمان
                </button>
            </form>
        </details>
        <section class="consultation-section">
            <div
                v-if="coordination_filter"
                class="panel glass consultation-card"
                data-coordination-filter
            >
                <h2>زمان‌های سازگار درخواست {{ coordination_filter.id }}</h2>
                <p v-if="coordination_filter.requested_coach_name">
                    مربی درخواستی:
                    {{ coordination_filter.requested_coach_name }}
                </p>
                <p class="muted">
                    زمان آزاد آینده با مربی و سهمیه انتخاب‌شده فیلتر شده است؛
                    توافق نهایی با دانشجو پیش از رزرو لازم است.
                </p>
                <Link href="/consultations?view=admin" class="text-link"
                    >نمایش همه زمان‌ها</Link
                >
            </div>
            <h2>
                {{
                    role === "student"
                        ? "انتخاب زمان مستقیم"
                        : "زمان‌های مشاوره"
                }}
            </h2>
            <div
                v-if="mentor_filter"
                class="panel glass consultation-card"
                data-mentor-filter
            >
                <h3>زمان‌های {{ mentor_filter.display_name }}</h3>
                <p class="muted">
                    در این فهرست فقط زمان‌های آزاد این مربی برای رزرو مستقیم
                    نمایش داده می‌شوند.
                </p>
                <div class="action-row">
                    <a
                        :href="`/mentors/${mentor_filter.slug}`"
                        class="text-link"
                        >پروفایل مربی</a
                    >
                    <Link
                        href="/consultations"
                        class="btn secondary"
                        data-clear-mentor
                        >همه مربیان و درخواست هماهنگی</Link
                    >
                </div>
            </div>
            <p
                v-if="!slots.data.length"
                class="muted"
                data-empty-consultation-slots
            >
                {{
                    mentor_filter
                        ? "این مربی در حال حاضر زمان آزادی برای رزرو مستقیم ندارد."
                        : "زمانی برای نمایش وجود ندارد."
                }}
            </p>
            <div class="consultation-grid">
                <ConsultationSlotCard
                    v-for="s in slots.data"
                    :key="s.id"
                    :slot="s"
                    :role="role"
                    :gateway-enabled="gateway_enabled"
                    :grants="grants"
                />
            </div>
            <Pagination :links="slots.links" />
        </section>
        <section class="consultation-section">
            <h2>
                {{ role === "student" ? "جلسه‌های من" : "جلسه‌ها و پیگیری" }}
            </h2>
            <div v-if="focusedBooking" class="notice" data-consultation-focus>
                <p>رزرو انتخاب‌شده</p>
                <Link :href="clearFocusUrl" class="text-link"
                    >نمایش همهٔ جلسه‌ها</Link
                >
            </div>
            <p v-if="!bookings.data.length" class="muted">
                هنوز جلسه‌ای ثبت نشده است.
            </p>
            <div class="consultation-grid">
                <article
                    v-for="b in bookings.data"
                    :data-booking-id="b.id"
                    :id="'consultation-' + b.id"
                    :key="b.id"
                    class="panel glass consultation-card"
                    :class="{
                        'reminder-focused': String(b.id) === focusedBooking,
                    }"
                >
                    <span class="status-badge">{{ labels[b.status] }}</span>
                    <h3>{{ b.coach_name }} · {{ b.student_name }}</h3>
                    <p>
                        {{ dateTime(b.starts_at) }} تا {{ dateTime(b.ends_at) }}
                    </p>
                    <p class="preserve-lines">{{ b.topic }}</p>
                    <p v-if="b.package_title">
                        پوشش پکیج: {{ b.package_title }} · بدون پرداخت جداگانه
                    </p>
                    <p v-else>{{ b.amount ? money(b.amount) : "رایگان" }}</p>
                    <p v-if="b.refund_status === 'pending'" class="muted">
                        لغو ثبت شد؛ بازپرداخت نیازمند بررسی و اقدام مدیریت است.
                        وجه خودکار برگردانده نشده است.
                    </p>
                    <div
                        v-if="b.status === 'pending_payment'"
                        class="stack-form"
                    >
                        <p>
                            مهلت پرداخت: {{ dateTime(b.expires_at) }}. جلسه پس
                            از تأیید پرداخت قطعی می‌شود.
                        </p>
                        <Link
                            v-if="b.can_pay && gateway_enabled"
                            :href="`/consultations/${b.id}/pay`"
                            method="post"
                            as="button"
                            class="btn primary"
                            >پرداخت و قطعی‌کردن جلسه</Link
                        ><Link href="/finance" class="btn secondary"
                            >پیگیری وضعیت پرداخت</Link
                        >
                    </div>
                    <p v-if="b.shared_summary" class="preserve-lines">
                        خلاصه جلسه: {{ b.shared_summary }}
                    </p>
                    <p v-if="b.cancellation_reason" class="muted">
                        دلیل لغو: {{ b.cancellation_reason }}
                    </p>
                    <a
                        v-if="b.can_join"
                        :href="`/consultations/${b.id}/join`"
                        class="btn primary"
                        target="_blank"
                        rel="noopener noreferrer"
                        >ورود به جلسه</a
                    >
                    <p v-else-if="b.status === 'confirmed'" class="muted">
                        ورود از ۱۵ دقیقه قبل از شروع تا پایان جلسه، پس از ثبت
                        لینک مربی فعال می‌شود.
                    </p>
                    <ConsultationAction
                        :booking="b"
                        :manager="role !== 'student'"
                    />
                </article>
            </div>
            <Pagination :links="bookings.links" />
        </section>
        <section v-if="requests" class="consultation-section">
            <h2>درخواست‌های هماهنگی</h2>
            <p v-if="!requests.data.length" class="muted">
                درخواستی ثبت نشده است.
            </p>
            <div class="consultation-grid">
                <article
                    v-for="r in requests.data"
                    :key="r.id"
                    :data-coordination-request-id="r.id"
                    class="panel glass consultation-card"
                >
                    <span class="status-badge">{{ labels[r.status] }}</span>
                    <h3>{{ r.student_name }}</h3>
                    <p>{{ dateTime(r.created_at) }}</p>
                    <p v-if="r.requested_mentor">
                        مربی درخواستی هنگام ثبت:
                        {{ r.requested_mentor.display_name }}
                    </p>
                    <p class="preserve-lines">{{ r.topic }}</p>
                    <p class="preserve-lines">
                        زمان‌های مناسب: {{ r.availability }}
                    </p>
                    <p v-if="r.resolution" class="preserve-lines">
                        {{ r.resolution }}
                    </p>
                    <ConsultationRequestAction
                        :item="r"
                        :admin="role === 'admin'"
                        :slots="slots.data"
                    />
                </article>
            </div>
            <Pagination :links="requests.links" />
        </section>
    </Shell>
</template>

<style scoped>
.reminder-focused {
    outline: 2px solid var(--teal);
    outline-offset: 4px;
    scroll-margin-block: 6rem;
}
</style>
