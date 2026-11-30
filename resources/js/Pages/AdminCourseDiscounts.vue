<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import { money } from "../finance";
import { fa, dateTime, tehranInput } from "../dates";
const props = defineProps({
    codes: Object,
    courses: Array,
    selected: Object,
    versions: Object,
});
const create = useForm({
    course_id: "",
    code: "",
    max_uses: "",
    per_user_limit: 1,
});
function definition() {
    const t = props.selected?.draft;
    return {
        kind: t?.kind ?? "fixed",
        value: t ? (t.kind === "fixed" ? t.value / 10 : t.value) : "",
        opens_at: tehranInput(t?.opens_at),
        closes_at: tehranInput(t?.closes_at),
        payment_plans: t?.payment_plans ? [...t.payment_plans] : ["full"],
    };
}
const draft = useForm({
    revision: props.selected?.revision,
    definition: definition(),
});
const saved = ref(JSON.stringify(draft.definition));
const dirty = computed(() => saved.value !== JSON.stringify(draft.definition));
const publish = useForm({
    revision: props.selected?.revision,
    reviewed: false,
});
const availability = useForm({
    revision: props.selected?.revision,
    enabled: !props.selected?.enabled,
});
watch(
    () => props.selected?.revision,
    (revision) => {
        draft.revision = revision;
        publish.revision = revision;
        publish.reviewed = false;
        availability.revision = revision;
        availability.enabled = !props.selected?.enabled;
    },
);
watch(
    () => props.selected?.id,
    () => {
        draft.definition = definition();
        saved.value = JSON.stringify(draft.definition);
        draft.clearErrors();
        publish.clearErrors();
        availability.clearErrors();
        publish.reviewed = false;
    },
);
function save() {
    const sent = JSON.stringify(draft.definition);
    draft
        .transform((data) => ({
            ...data,
            definition: {
                ...data.definition,
                value:
                    Number(data.definition.value) *
                    (data.definition.kind === "fixed" ? 10 : 1),
            },
        }))
        .patch("/admin/course-discounts/" + props.selected.id + "/draft", {
            preserveScroll: true,
            onSuccess: () => (saved.value = sent),
        });
}
</script>
<template>
    <Head title="کدهای تخفیف دوره" /><Shell
        title="کدهای تخفیف دوره"
        role="admin"
    >
        <section class="page-intro">
            <div>
                <h1>کدهای تخفیف دوره</h1>
                <p class="muted">
                    شیوه‌های مشمول را در هر نسخه انتخاب کنید؛ هر رزرو شرایط خودش
                    را دارد.
                </p>
            </div>
        </section>
        <details class="glass panel-card">
            <summary>ساخت کد تازه</summary>
            <form
                class="form-stack"
                data-discount-create
                @submit.prevent="create.post('/admin/course-discounts')"
            >
                <label
                    >دوره<select
                        name="discount_course"
                        v-model="create.course_id"
                        required
                    >
                        <option disabled value="">انتخاب دوره</option>
                        <option
                            v-for="course in courses"
                            :key="course.id"
                            :value="course.id"
                        >
                            {{ course.title }}
                        </option>
                    </select></label
                >
                <label
                    >کد با حروف لاتین، عدد و خط تیره<input
                        name="discount_code"
                        v-model="create.code"
                        maxlength="32"
                        minlength="4"
                        dir="ltr"
                        autocomplete="off"
                        required
                /></label>
                <label
                    >سقف کل استفاده<input
                        name="discount_max_uses"
                        v-model.number="create.max_uses"
                        type="number"
                        min="1"
                        max="1000000"
                        required
                /></label>
                <label
                    >سقف استفاده هر حساب<input
                        name="discount_per_user_limit"
                        v-model.number="create.per_user_limit"
                        type="number"
                        min="1"
                        max="1000"
                        required
                /></label>
                <p class="caption muted">
                    دوره، کد و سقف‌ها پس از ساخت ثابت‌اند. سقف، رزرو معتبر و
                    استفادهٔ تخصیص‌یافته را در همهٔ نوبت‌ها و نسخه‌های این کد در
                    بر می‌گیرد.
                </p>
                <p
                    v-for="(error, key) in create.errors"
                    :key="key"
                    class="field-error"
                    role="alert"
                >
                    {{ error }}
                </p>
                <button class="btn primary" :disabled="create.processing">
                    ساخت پیش‌نویس کد
                </button>
            </form>
        </details>
        <section
            v-if="selected"
            class="consultation-section form-stack"
            data-discount-selected
        >
            <section class="glass panel-card form-stack">
                <h2>
                    <span dir="ltr">{{ selected.code }}</span> ·
                    {{ selected.course.title }}
                </h2>
                <p>
                    نسخه فعال: {{ fa(selected.current_version) }} ·
                    {{ selected.enabled ? "رزرو تازه مجاز" : "رزرو تازه بسته" }}
                </p>
                <p>
                    مصرف و رزرو معتبر: {{ fa(selected.usage.total) }} از
                    {{ fa(selected.max_uses) }} · سقف هر حساب
                    {{ fa(selected.per_user_limit) }}
                </p>
                <p class="caption muted">
                    رزرو بی‌وجه پس از پایان مهلت سهم مصرف را آزاد می‌کند. رسید
                    ثبت‌شده در مهلت اصلی تا پایان بررسی سهم را نگه می‌دارد؛
                    استفادهٔ تخصیص‌یافته با بازپرداخت دوباره آزاد نمی‌شود. تعداد
                    نمایش‌داده‌شده ممکن است تا ثبت درخواست تازه تغییر کند.
                </p>
            </section>
            <form
                class="glass panel-card form-stack"
                data-discount-draft
                @submit.prevent="save"
            >
                <h2>پیش‌نویس شرایط بعدی</h2>
                <fieldset>
                    <legend>شیوه‌های پرداخت شخصی مشمول این نسخه</legend>
                    <label class="check-label"
                        ><input
                            name="discount_plan_full"
                            type="checkbox"
                            value="full"
                            v-model="draft.definition.payment_plans"
                        />پرداخت یکجا</label
                    >
                    <label class="check-label"
                        ><input
                            name="discount_plan_installments"
                            type="checkbox"
                            value="installments"
                            v-model="draft.definition.payment_plans"
                        />پرداخت اقساطی با برنامه معتبر و فعال نوبت</label
                    >
                    <p class="caption muted">
                        دست‌کم یک شیوه را انتخاب کنید. در اقساط، مبلغ نهایی به
                        نسبت مبلغ اقساط تقسیم و تا تومان کامل گرد می‌شود؛ هر قسط
                        باید دست‌کم یک تومان بماند. مبلغ و سررسید رزرو قبلی
                        تغییر نمی‌کند.
                    </p>
                </fieldset>
                <label
                    >نوع تخفیف<select
                        name="discount_kind"
                        v-model="draft.definition.kind"
                    >
                        <option value="fixed">مبلغ ثابت</option>
                        <option value="percent">درصد</option>
                    </select></label
                >
                <label
                    >{{
                        draft.definition.kind === "fixed"
                            ? "مبلغ تخفیف، تومان"
                            : "درصد تخفیف"
                    }}<input
                        name="discount_value"
                        v-model.number="draft.definition.value"
                        type="number"
                        min="1"
                        :max="
                            draft.definition.kind === 'percent'
                                ? 99
                                : 100000000000
                        "
                        required
                /></label>
                <label
                    >شروع اعتبار، اختیاری، ساعت تهران<input
                        name="discount_opens_at"
                        v-model="draft.definition.opens_at"
                        type="datetime-local"
                /></label>
                <label
                    >پایان اعتبار، اختیاری، ساعت تهران<input
                        name="discount_closes_at"
                        v-model="draft.definition.closes_at"
                        type="datetime-local"
                /></label>
                <p class="caption muted">
                    جای خالی یعنی بدون محدودیت آن سمت بازه. درصد تخفیف تا تومان
                    کامل رو به پایین گرد می‌شود؛ مبلغ نهایی باید مثبت بماند. یک
                    کد تنها در شیوه‌های انتخاب‌شده این نسخه قابل استفاده است؛ با
                    پوشش سازمانی یا کد دیگر جمع نمی‌شود.
                </p>
                <p
                    v-for="(error, key) in draft.errors"
                    :key="key"
                    class="field-error"
                    role="alert"
                >
                    {{ error }}
                </p>
                <button class="btn primary" :disabled="draft.processing">
                    ذخیره شرایط خصوصی
                </button>
            </form>
            <section class="glass panel-card form-stack">
                <h2>بررسی شرایط ذخیره‌شده</h2>
                <p v-if="selected.draft">
                    شیوه‌های مشمول:
                    {{
                        (selected.draft.payment_plans ?? ["full"])
                            .map((plan) =>
                                plan === "full" ? "یکجا" : "اقساطی",
                            )
                            .join("، ")
                    }}
                </p>
                <template v-if="selected.draft"
                    ><p>
                        {{
                            selected.draft.kind === "fixed"
                                ? money(selected.draft.value)
                                : fa(selected.draft.value) + " درصد"
                        }}
                    </p>
                    <p>
                        شروع:
                        {{
                            selected.draft.opens_at
                                ? dateTime(selected.draft.opens_at)
                                : "بدون محدودیت"
                        }}
                        · پایان:
                        {{
                            selected.draft.closes_at
                                ? dateTime(selected.draft.closes_at)
                                : "بدون محدودیت"
                        }}
                    </p></template
                >
                <p v-else class="muted">شرایط هنوز ذخیره نشده است.</p>
                <p v-if="dirty" class="muted">
                    تغییرات فرم ذخیره نشده‌اند؛ پیش از انتشار ذخیره کنید.
                </p>
                <form
                    class="form-stack"
                    data-discount-publish
                    @submit.prevent="
                        publish.post(
                            '/admin/course-discounts/' +
                                selected.id +
                                '/publish',
                            { preserveScroll: true },
                        )
                    "
                >
                    <label class="check-label"
                        ><input
                            name="discount_reviewed"
                            type="checkbox"
                            v-model="publish.reviewed"
                            required
                        />دوره، سقف مصرف، مبلغ و بازهٔ همین شرایط ذخیره‌شده را
                        بررسی کردم.</label
                    >
                    <p
                        v-for="(error, key) in publish.errors"
                        :key="key"
                        class="field-error"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                    <button
                        class="btn primary"
                        :disabled="
                            publish.processing || dirty || !selected.draft
                        "
                    >
                        انتشار و فعال‌سازی این نسخه
                    </button>
                </form>
                <form
                    v-if="selected.current_version"
                    class="form-stack"
                    data-discount-availability
                    @submit.prevent="
                        availability.post(
                            '/admin/course-discounts/' +
                                selected.id +
                                '/availability',
                            { preserveScroll: true },
                        )
                    "
                >
                    <p class="caption muted">
                        بستن کد یا ویرایش نسخه، مبلغ رزرو قبلی را عوض نمی‌کند.
                        وجه دیررس فقط در صورت آزادبودن سقف کد و ظرفیت دوره تخصیص
                        می‌یابد؛ در غیر این صورت برای رسیدگی حفظ می‌شود.
                    </p>
                    <p
                        v-for="(error, key) in availability.errors"
                        :key="key"
                        class="field-error"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                    <button
                        class="btn secondary"
                        :disabled="availability.processing"
                    >
                        {{
                            selected.enabled
                                ? "بستن رزرو تازه با کد"
                                : "بازکردن رزرو تازه با کد"
                        }}
                    </button>
                </form>
            </section>
            <details class="glass panel-card">
                <summary>سوابق ثابت شرایط</summary>
                <article
                    v-for="version in versions?.data"
                    :key="version.number"
                    class="consultation-section"
                    :data-discount-version="version.number"
                >
                    <h3>نسخه {{ fa(version.number) }}</h3>
                    <p>
                        شیوه‌های مشمول:
                        {{
                            (version.definition.terms.payment_plans ?? ["full"])
                                .map((plan) =>
                                    plan === "full" ? "یکجا" : "اقساطی",
                                )
                                .join("، ")
                        }}
                    </p>
                    <p>{{ dateTime(version.published_at) }}</p>
                    <p>
                        {{
                            version.definition.terms.kind === "fixed"
                                ? money(version.definition.terms.value)
                                : fa(version.definition.terms.value) + " درصد"
                        }}
                    </p>
                    <p>
                        شروع:
                        {{
                            version.definition.terms.opens_at
                                ? dateTime(version.definition.terms.opens_at)
                                : "بدون محدودیت"
                        }}
                        · پایان:
                        {{
                            version.definition.terms.closes_at
                                ? dateTime(version.definition.terms.closes_at)
                                : "بدون محدودیت"
                        }}
                    </p>
                </article>
                <Pagination :links="versions?.links" />
            </details>
        </section>
        <section class="consultation-section">
            <h2>کدهای ثبت‌شده</h2>
            <p v-if="!codes.data.length" class="muted">
                هنوز کدی ساخته نشده است.
            </p>
            <article
                v-for="code in codes.data"
                :key="code.id"
                class="glass panel-card consultation-section"
                :data-discount-code="code.id"
            >
                <h3>
                    <span dir="ltr">{{ code.code }}</span>
                </h3>
                <p>
                    {{ code.course.title }} ·
                    {{ code.enabled ? "باز" : "بسته" }} ·
                    {{ fa(code.usage.total) }} از {{ fa(code.max_uses) }}
                </p>
                <Link
                    class="btn secondary"
                    :href="'/admin/course-discounts/' + code.id"
                    >شرایط و سابقه</Link
                >
            </article>
            <Pagination :links="codes.links" />
        </section>
    </Shell>
</template>
