<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import OrganizationDefinition from "../Components/OrganizationDefinition.vue";
import { fa, dateTime } from "../dates";
const props = defineProps({
    organization: Object,
    revision: Number,
    fingerprint: String,
    commitments: Array,
    changes: Object,
    history: Object,
    historyInvalid: Boolean,
});
const definition = () => ({
    name: props.organization.name,
    type: props.organization.type,
    status: props.organization.status,
});
const form = useForm({
    revision: props.revision,
    fingerprint: props.fingerprint,
    definition: definition(),
    reviewed: false,
    reason: "",
    resume_reviewed: false,
});
const saved = ref(JSON.stringify(form.definition));
const dirty = computed(() => saved.value !== JSON.stringify(form.definition));
const suspending = computed(
    () =>
        props.organization.status !== "suspended" &&
        form.definition.status === "suspended",
);
const resuming = computed(
    () =>
        props.organization.status !== "active" &&
        form.definition.status === "active",
);
const insufficient = computed(() => props.commitments.some((row) => !row.fits));
watch(
    () => [props.organization.id, props.revision, props.fingerprint],
    () => {
        form.revision = props.revision;
        form.fingerprint = props.fingerprint;
        form.definition = definition();
        form.reason = "";
        form.reviewed = false;
        form.resume_reviewed = false;
        saved.value = JSON.stringify(form.definition);
        form.clearErrors();
    },
);
watch(
    () => JSON.stringify(form.definition),
    () => {
        form.reviewed = false;
        form.resume_reviewed = false;
    },
);
watch(suspending, (value) => {
    if (!value) form.reason = "";
});
</script>
<template>
    <Head :title="'مشخصات سازمان: ' + organization.name" />
    <Shell title="مشخصات و وضعیت سازمان" role="admin">
        <Link href="/admin/organizations" class="text-link"
            >دانشگاه‌ها و شرکت‌ها</Link
        >
        <section class="page-intro">
            <div>
                <h1>مشخصات و وضعیت سازمان</h1>
                <p class="muted">
                    نام نمایشی، نوع و وضعیت مجموعه را با حفظ سابقه مدیریت کنید.
                </p>
            </div>
        </section>
        <section class="glass panel-card" data-organization-current>
            <OrganizationDefinition :definition="organization" />
            <p class="caption muted">
                مدیران و عضویت‌ها جداگانه مدیریت می‌شوند. تغییر نام، نام ثابت
                صورتحساب‌های قبلی را عوض نمی‌کند.
            </p>
        </section>
        <section class="glass panel-card">
            <h2>ویرایش سازمان</h2>
            <form
                class="form-stack"
                data-organization-edit
                @submit.prevent="
                    form.patch('/admin/organizations/' + organization.id, {
                        preserveScroll: true,
                    })
                "
            >
                <label
                    >نام نمایشی سازمان<input
                        v-model="form.definition.name"
                        name="organization_name"
                        required
                        minlength="3"
                        maxlength="150"
                /></label>
                <label
                    >نوع سازمان<select
                        v-model="form.definition.type"
                        name="organization_type"
                    >
                        <option value="company">شرکت</option>
                        <option value="university">دانشگاه</option>
                    </select></label
                >
                <label
                    >وضعیت<select
                        v-model="form.definition.status"
                        name="organization_status"
                    >
                        <option value="active">فعال</option>
                        <option value="suspended">معلق</option>
                    </select></label
                >
                <aside v-if="suspending" class="notice">
                    <p>
                        تعلیق، دسترسی پنل سازمان و ثبت‌نام گروهی تازه را
                        می‌بندد. عضویت‌ها، آموزش ثبت‌نام‌های فعال قبلی، صورتحساب
                        و پرداخت‌های قبلی حفظ می‌شوند.
                    </p>
                </aside>
                <label v-if="suspending"
                    >دلیل خصوصی تعلیق<textarea
                        v-model="form.reason"
                        name="organization_reason"
                        required
                        minlength="3"
                        maxlength="2000"
                        rows="4"
                    ></textarea>
                </label>
                <aside v-if="resuming" class="notice">
                    <p>
                        بازفعال‌سازی، تعهد صندلی استفاده‌نشده مجوزهای فعال و
                        دارای مهلت را دوباره در ظرفیت نوبت‌ها حساب می‌کند.
                        سامانه پیش از ثبت، ظرفیت و مجوزهای فعلی را دوباره بررسی
                        می‌کند.
                    </p>
                    <p v-if="insufficient">
                        ظرفیت فعلی برای بازگشت همه تعهدها کافی نیست. ابتدا
                        نوبت‌های زیر را بررسی و سپس صفحه را تازه کنید.
                    </p>
                </aside>
                <label
                    v-if="resuming"
                    class="check-label"
                    data-organization-resume-review
                    ><input
                        type="checkbox"
                        v-model="form.resume_reviewed"
                        :disabled="insufficient"
                    />بازفعال‌سازی و بازگشت تعهد سهمیه‌های معتبر فعلی را بررسی و
                    تأیید می‌کنم.</label
                >
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="form.reviewed"
                        name="organization_reviewed"
                        :disabled="!dirty"
                    />نام، نوع و وضعیت همین سازمان را بررسی کرده‌ام و ثبت
                    تغییرات را تأیید می‌کنم.</label
                >
                <p v-for="(error, key) in form.errors" :key="key" class="error">
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="
                        form.processing ||
                        !dirty ||
                        !form.reviewed ||
                        (resuming && (!form.resume_reviewed || insufficient))
                    "
                >
                    ثبت تغییرات سازمان
                </button>
            </form>
        </section>
        <section
            v-if="commitments.length"
            class="glass panel-card"
            data-organization-commitments
        >
            <h2>سهمیه‌های معتبر فعلی</h2>
            <p class="muted">
                ظرفیت‌ها برای آگاهی از وضعیت فعلی‌اند و هنگام ثبت دوباره بررسی
                می‌شوند.
            </p>
            <article
                v-for="row in commitments"
                :key="row.cohort_id"
                class="panel-card"
                style="overflow-wrap: anywhere"
            >
                <h3>{{ row.title }}</h3>
                <p>
                    صندلی معتبر استفاده‌نشده این سازمان:
                    {{ fa(row.unused_seats) }} · ظرفیت آزاد فعلی:
                    {{ fa(row.available) }}
                </p>
                <p
                    v-if="organization.status !== 'active' && !row.fits"
                    class="error"
                >
                    ظرفیت فعلی برای بازگشت این تعهد کافی نیست.
                </p>
                <Link
                    :href="'/admin/cohorts/' + row.cohort_id + '/edit'"
                    class="text-link"
                    >بررسی ظرفیت نوبت</Link
                >
            </article>
        </section>
        <section
            v-if="changes?.data.length"
            class="glass panel-card"
            data-organization-history
        >
            <h2>سابقه خصوصی تغییرات</h2>
            <p v-for="change in changes.data" :key="change.number">
                <Link
                    :href="
                        '/admin/organizations/' +
                        organization.id +
                        '/edit?change=' +
                        change.number
                    "
                    class="text-link"
                    >تغییر {{ fa(change.number) }}</Link
                >
                · {{ dateTime(change.recorded_at) }}
            </p>
            <Pagination :page="changes" />
            <p v-if="historyInvalid" class="notice">
                این سابقه قابل تأیید یا خواندن نیست؛ وضعیت جاری سازمان تغییری
                نکرده است.
            </p>
            <template v-if="history"
                ><h3>پیش از تغییر {{ fa(history.number) }}</h3>
                <OrganizationDefinition :definition="history.before" />
                <h3>پس از تغییر {{ fa(history.number) }}</h3>
                <OrganizationDefinition :definition="history.after" />
                <p
                    v-if="history.reason"
                    style="white-space: pre-wrap; overflow-wrap: anywhere"
                >
                    دلیل خصوصی تعلیق: {{ history.reason }}
                </p></template
            >
        </section>
    </Shell>
</template>
