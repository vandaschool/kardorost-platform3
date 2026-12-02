<script setup>
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import { computed, watch } from "vue";
import Pagination from "../Components/Pagination.vue";
import Shell from "../Layouts/Shell.vue";
import Empty from "../Components/Empty.vue";
import MembershipEnd from "../Components/MembershipEnd.vue";
import Icon from "../Components/Icon.vue";
const props = defineProps({
    organization: Object,
    organizations: Array,
    members: Array,
    inactiveOrganizations: Array,
    memberCount: Number,
    filters: Object,
    pagination: Object,
});
const filters = useForm({ ...props.filters });
const filtered = computed(() =>
    Object.entries(props.filters || {}).some(
        ([key, value]) =>
            value != null &&
            value !== "" &&
            !(["kind", "activity"].includes(key) && value === "all"),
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
    filters.get("/organization", { preserveState: true, preserveScroll: true });
}
function clearFilters() {
    router.get(
        "/organization",
        {},
        { preserveState: true, preserveScroll: true },
    );
}
const fa = (n) => new Intl.NumberFormat("fa-IR").format(n);
</script>
<template>
    <Head title="سازمان من" /><Shell title="سازمان من" role="org_admin"
        ><section class="page-intro organization-intro">
            <div>
                <span class="eyebrow">همراه رشد اعضای مجموعه</span>
                <h1>{{ organization?.name || "پنل سازمان" }}</h1>
                <p class="muted">
                    اعضا و گزارش‌های فردی مجموعه خود را از اینجا دنبال کنید.
                </p>
            </div>
            <select
                v-if="
                    organizations.length > 1 ||
                    (!organization && organizations.length)
                "
                aria-label="انتخاب سازمان"
                :value="organization?.id || ''"
                @change="
                    router.post('/organization/switch', {
                        organization_id: $event.target.value,
                    })
                "
            >
                <option v-if="!organization" disabled value="">
                    انتخاب سازمان
                </option>
                <option v-for="o in organizations" :key="o.id" :value="o.id">
                    {{ o.name }}
                </option>
            </select>
        </section>
        <aside
            v-for="item in inactiveOrganizations"
            :key="item.id"
            class="notice"
            data-inactive-organization
            style="overflow-wrap: anywhere"
        >
            <p>
                دسترسی مدیریتی {{ item.name }} در وضعیت تعلیق است. برای پیگیری
                با پشتیبانی هماهنگ کنید.
            </p>
        </aside>
        <Empty
            v-if="!organization"
            icon="Building2"
            title="سازمان فعالی به شما متصل نیست"
            text="تعیین مدیر سازمان توسط مدیریت کاردرست انجام می‌شود." /><template
            v-else
            ><Link href="/organization/licenses" class="btn primary"
                >سهمیه‌ها و ثبت‌نام گروهی</Link
            >
            <section class="stats-grid">
                <div class="stat-card glass">
                    <span class="stat-icon teal"><Icon name="Users" /></span>
                    <div>
                        <strong data-organization-member-total>{{
                            fa(memberCount)
                        }}</strong
                        ><span>عضو مجموعه</span>
                    </div>
                </div>
                <div class="stat-card glass">
                    <span class="stat-icon gold"
                        ><Icon name="Building2"
                    /></span>
                    <div>
                        <strong class="stat-text">{{
                            organization.type === "university"
                                ? "دانشگاه"
                                : "شرکت"
                        }}</strong
                        ><span>نوع مجموعه</span>
                    </div>
                </div>
                <div class="stat-card glass">
                    <span class="stat-icon navy"
                        ><Icon name="ShieldCheck"
                    /></span>
                    <div>
                        <strong class="stat-text">فعال</strong
                        ><span>وضعیت سازمان</span>
                    </div>
                </div>
            </section>
            <section class="glass panel-card">
                <div class="section-heading">
                    <h2>اعضای مجموعه</h2>
                    <span class="muted caption"
                        >دسترسی به گزارش کامل اعضای همین سازمان</span
                    >
                </div>
                <p class="muted">
                    عضو تازه را با دعوت تکی یا فایل CSV اضافه کنید. تا پذیرش
                    فرد، گزارش او در اختیار سازمان قرار نمی‌گیرد.
                </p>
                <Link href="/organization/invitations" class="btn primary"
                    ><Icon name="UserPlus" :size="17" />دعوت تکی یا گروهی
                    اعضا</Link
                >
                <form
                    class="member-directory-filters"
                    data-organization-member-filters
                    @submit.prevent="search"
                >
                    <label
                        >نام یا موبایل<input
                            v-model="filters.q"
                            name="member_q"
                            type="search"
                            maxlength="150"
                    /></label>
                    <label
                        >شناسه عضو<input
                            v-model="filters.id"
                            name="member_id_filter"
                            inputmode="numeric"
                            maxlength="20"
                            dir="ltr"
                    /></label>
                    <label
                        >نوع عضویت<select
                            v-model="filters.kind"
                            name="member_kind"
                        >
                            <option value="all">همه عضویت‌ها</option>
                            <option value="member">عضو</option>
                            <option value="manager">مدیر</option>
                        </select></label
                    >
                    <label
                        >وضعیت حساب<select
                            v-model="filters.activity"
                            name="member_activity"
                        >
                            <option value="all">همه حساب‌ها</option>
                            <option value="active">فعال</option>
                            <option value="inactive">غیرفعال</option>
                        </select></label
                    >
                    <div class="button-row">
                        <button
                            class="btn primary"
                            :disabled="filters.processing"
                        >
                            جست‌وجو</button
                        ><button
                            type="button"
                            class="btn secondary"
                            data-clear-member-filters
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
                    class="caption muted member-directory-count"
                    data-member-directory-count
                >
                    {{
                        pagination.total
                            ? pagination.from
                                ? `${fa(pagination.from)} تا ${fa(pagination.to)} از ${fa(pagination.total)} عضو`
                                : `${fa(pagination.total)} عضو در فهرست وجود دارد؛ این صفحه خالی است.`
                            : "موردی برای نمایش وجود ندارد."
                    }}
                </p>
                <Link
                    v-if="pagination.total && !pagination.from"
                    :href="pagination.first_page_url"
                    class="text-link"
                    data-first-member-page
                    >بازگشت به صفحه اول این فهرست</Link
                >
                <Empty
                    v-if="!members.length"
                    icon="Users"
                    :title="
                        pagination.total
                            ? 'این صفحه از فهرست خالی است'
                            : filtered
                              ? 'عضوی با این شرایط پیدا نشد'
                              : 'عضوی برای نمایش وجود ندارد'
                    "
                    :text="
                        pagination.total
                            ? 'به صفحه اول فهرست برگردید.'
                            : 'فیلترها را تغییر دهید یا پاک کنید.'
                    "
                />
                <article
                    v-for="m in members"
                    :key="
                        organization.id +
                        '-' +
                        m.id +
                        '-' +
                        m.pivot.membership_key
                    "
                    :data-member="m.id"
                >
                    <Link
                        :href="'/organization/members/' + m.id"
                        class="simple-row"
                        ><span class="avatar">{{ m.name.slice(0, 1) }}</span>
                        <div class="grow">
                            <strong>{{ m.name }}</strong
                            ><small dir="ltr">{{ m.phone }}</small>
                        </div>
                        <span class="text-link"
                            >گزارش فردی<Icon
                                name="ChevronLeft"
                                :size="17" /></span
                    ></Link>
                    <MembershipEnd
                        v-if="m.pivot.kind === 'member'"
                        :url="'/organization/members/' + m.id + '/remove'"
                        :membership-key="m.pivot.membership_key"
                        label="پایان عضویت"
                    />
                </article>
            </section>
            <Pagination :page="pagination" preserve-state /></template
    ></Shell>
</template>

<style scoped>
.member-directory-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 16px;
    margin-top: 20px;
}
.member-directory-filters > * {
    min-width: 0;
}
.member-directory-filters .button-row {
    align-self: end;
    flex-wrap: wrap;
}
.member-directory-count {
    margin: 16px 0;
}

.organization-intro {
    overflow-wrap: anywhere;
}
.organization-intro > div {
    min-width: 0;
    max-width: 100%;
}
.organization-intro select {
    min-width: 0;
    max-width: 100%;
}
</style>
