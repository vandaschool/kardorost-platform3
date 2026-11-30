<script setup>
import { computed, ref, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import CourseBenefitTerms from "./CourseBenefitTerms.vue";
import Icon from "./Icon.vue";
import { money, dateOnly } from "../finance";
import { fa } from "../dates";
const props = defineProps({ cohort: Object, coursePrice: Number });
const form = useForm({ payment_plan: "full", discount_code: "" });
const discount = ref(null),
    previewError = ref(""),
    checking = ref(false);
let requestNumber = 0;
watch(
    () => [form.discount_code, form.payment_plan],
    () => {
        requestNumber++;
        discount.value = null;
        previewError.value = "";
        checking.value = false;
    },
);
watch(
    () => props.cohort.id,
    () => {
        form.discount_code = "";
        discount.value = null;
    },
);
async function preview() {
    const current = ++requestNumber;
    const code = form.discount_code;
    checking.value = true;
    previewError.value = "";
    discount.value = null;
    try {
        const response = await fetch(
            "/cohorts/" +
                props.cohort.id +
                "/discount-preview?discount_code=" +
                encodeURIComponent(code) +
                "&payment_plan=" +
                encodeURIComponent(form.payment_plan),
            { headers: { Accept: "application/json" }, cache: "no-store" },
        );
        const data = await response.json();
        if (current !== requestNumber || code !== form.discount_code) return;
        if (!response.ok || !data.quote) {
            previewError.value =
                data.errors?.discount_code?.[0] ??
                "بررسی کد انجام نشد؛ شرایط یا دسترسی خود را بررسی کنید.";
        } else discount.value = data.quote;
    } catch {
        if (current === requestNumber)
            previewError.value = "بررسی کد در دسترس نیست؛ دوباره تلاش کنید.";
    } finally {
        if (current === requestNumber) checking.value = false;
    }
}
const scheduled = computed(() =>
    discount.value?.payment_plan === "installments"
        ? discount.value.schedule
        : props.cohort.installment_plan,
);
const formats = { live: "زنده", recorded: "ویدیویی", hybrid: "ترکیبی" };
</script>
<template>
    <div class="cohort-checkout">
        <div class="cohort-option">
            <span
                ><Icon name="CalendarDays" :size="16" />{{ cohort.title }} ·
                {{ formats[cohort.format] }}</span
            ><button
                class="btn secondary"
                :disabled="
                    form.processing ||
                    checking ||
                    (!!form.discount_code.trim() && !discount)
                "
                @click="form.post('/cohorts/' + cohort.id + '/enroll')"
            >
                ثبت‌نام<Icon name="ArrowLeft" :size="16" />
            </button>
        </div>
        <p v-if="cohort.available_seats !== undefined" class="caption muted">
            ظرفیت آزاد برای ثبت‌نام تازه: {{ fa(cohort.available_seats) }}
        </p>
        <label v-if="cohort.installment_enabled"
            >روش پرداخت<select v-model="form.payment_plan">
                <option value="full">یکجا</option>
                <option value="installments">
                    اقساطی؛ فعال‌سازی با پرداخت قسط اول
                </option>
            </select></label
        >
        <details v-if="cohort.installment_enabled" class="checkout-schedule">
            <summary>مبلغ و سررسید اقساط</summary>
            <p v-for="part in scheduled" :key="part.sequence">
                <strong
                    >قسط {{ fa(part.sequence) }} ·
                    {{ money(part.amount) }}</strong
                ><span>{{
                    part.sequence === 1
                        ? "هنگام ثبت‌نام"
                        : dateOnly(part.due_date)
                }}</span>
            </p>
        </details>
        <details
            v-if="coursePrice > 0"
            class="checkout-schedule"
            data-discount-checkout
        >
            <summary>کد تخفیف دارید؟</summary>
            <label
                >کد تخفیف<input
                    name="checkout_discount_code"
                    v-model="form.discount_code"
                    maxlength="32"
                    dir="ltr"
                    autocomplete="off"
            /></label>
            <button
                type="button"
                class="btn secondary"
                data-discount-preview
                :disabled="checking || !form.discount_code.trim()"
                @click="preview"
            >
                {{ checking ? "در حال بررسی…" : "بررسی مبلغ با کد" }}
            </button>
            <p v-if="previewError" class="field-error" role="alert">
                {{ previewError }}
            </p>
            <p v-if="discount" class="caption" data-discount-quote>
                مبلغ اولیه {{ money(discount.base_amount) }} · تخفیف
                {{ money(discount.discount_amount) }} · مبلغ نهایی
                {{ money(discount.final_amount) }}
            </p>
            <div
                v-if="discount?.payment_plan === 'installments'"
                data-discount-installments
            >
                <p v-for="part in discount.schedule" :key="part.sequence">
                    قسط {{ fa(part.sequence) }}: {{ money(part.amount) }} ·
                    {{
                        part.sequence === 1
                            ? "هنگام ثبت‌نام"
                            : dateOnly(part.due_date)
                    }}
                </p>
            </div>
            <p class="caption muted">
                کد برای شیوه پرداخت شخصی انتخاب‌شده بررسی می‌شود. این بررسی سهم
                مصرف را رزرو نمی‌کند؛ مبلغ و امکان استفاده هنگام ثبت‌نام دوباره
                بررسی و برای همان رزرو ثابت می‌شوند. برای ثبت‌نام بدون کد، آن را
                پاک کنید.
            </p>
        </details>
        <CourseBenefitTerms :definition="cohort.consultation_benefit" />
        <p
            v-for="(v, k) in form.errors"
            :key="k"
            class="field-error"
            role="alert"
        >
            {{ v }}
        </p>
    </div>
</template>
