<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import CourseCatalogDefinition from "../Components/CourseCatalogDefinition.vue";
import { fa, dateTime } from "../dates";
import { money } from "../finance";
const props = defineProps({
    course: Object,
    revision: Number,
    fingerprint: String,
    enabledInstallmentCohorts: Array,
    changes: Object,
    history: Object,
    historyInvalid: Boolean,
});
const definition = () => ({
    title: props.course.title,
    description: props.course.description,
    stage: Number(props.course.stage),
    price: props.course.price / 10,
    is_published: props.course.is_published,
});
const form = useForm({
    revision: props.revision,
    fingerprint: props.fingerprint,
    definition: definition(),
    reviewed: false,
    price_reviewed: false,
});
const saved = ref(JSON.stringify(form.definition));
const dirty = computed(() => saved.value !== JSON.stringify(form.definition));
const priceChanged = computed(
    () => Number(form.definition.price) * 10 !== props.course.price,
);
const priceBlocked = computed(
    () => priceChanged.value && props.enabledInstallmentCohorts.length > 0,
);
watch(
    () => [props.course.id, props.revision, props.fingerprint],
    () => {
        form.revision = props.revision;
        form.fingerprint = props.fingerprint;
        form.definition = definition();
        saved.value = JSON.stringify(form.definition);
        form.reviewed = false;
        form.price_reviewed = false;
        form.clearErrors();
    },
);
watch(
    () => JSON.stringify(form.definition),
    () => {
        form.reviewed = false;
        form.price_reviewed = false;
    },
);
const path = computed(() => "/admin/courses/" + props.course.id);
</script>
<template>
    <Head :title="'مشخصات دوره: ' + course.title" />
    <Shell title="مشخصات و انتشار دوره" role="admin">
        <Link href="/admin/courses" class="text-link">مدیریت دوره‌ها</Link>
        <section class="page-intro">
            <div>
                <h1>مشخصات و انتشار دوره</h1>
                <p class="muted">
                    تغییر ثبت‌شده در کاتالوگ نمایش داده می‌شود؛ سابقه و
                    قراردادهای قبلی محفوظ می‌مانند.
                </p>
            </div>
        </section>
        <section class="glass panel-card" data-course-catalog-current>
            <h2>مشخصات فعلی</h2>
            <CourseCatalogDefinition :definition="course" />
            <p class="caption muted">
                نشانی دوره و مدرس از این فرم عوض نمی‌شوند. مخفی‌کردن دوره،
                ثبت‌نام تازه و صفحه عمومی را می‌بندد؛ ثبت‌نام آموزشی و صورتحساب
                قبلی حذف نمی‌شوند.
            </p>
            <a
                v-if="course.is_published"
                :href="'/catalog/' + course.slug"
                class="text-link"
                >صفحه عمومی دوره</a
            >
        </section>
        <section class="glass panel-card">
            <h2>ویرایش مشخصات</h2>
            <form
                class="form-stack"
                data-course-catalog-form
                @submit.prevent="form.patch(path, { preserveScroll: true })"
            >
                <label
                    >عنوان دوره<input
                        v-model="form.definition.title"
                        name="catalog_title"
                        required
                        minlength="3"
                        maxlength="150"
                /></label>
                <label
                    >توضیح دوره<textarea
                        v-model="form.definition.description"
                        name="catalog_description"
                        required
                        minlength="3"
                        maxlength="5000"
                        rows="6"
                    ></textarea>
                </label>
                <label
                    >مرحله مسیر<select
                        v-model.number="form.definition.stage"
                        name="catalog_stage"
                    >
                        <option :value="1">خودشناسی شغلی</option>
                        <option :value="2">تصمیم‌گیری شغلی</option>
                        <option :value="3">بازنگری شغلی</option>
                    </select></label
                >
                <label
                    >قیمت خرید تازه، تومان<input
                        v-model="form.definition.price"
                        name="catalog_price"
                        type="number"
                        min="0"
                        max="1000000000"
                        step="1"
                        required
                /></label>
                <p class="caption muted">
                    صفر یعنی رایگان. مبلغ رزرو معتبر، صورتحساب، تخفیف ثبت‌شده و
                    پرداخت قبلی با تغییر قیمت عوض نمی‌شوند.
                </p>
                <aside
                    v-if="enabledInstallmentCohorts.length"
                    class="notice"
                    data-catalog-enabled-plans
                >
                    <p>
                        برای تغییر قیمت، ابتدا برنامه اقساط فعال این نوبت‌ها را
                        در تنظیمات مالی غیرفعال کنید. سپس می‌توانید برنامه تازه
                        را متناسب با قیمت جدید تعریف کنید؛ اقساط صادرشده قبلی
                        حفظ می‌شوند.
                    </p>
                    <p
                        v-for="cohort in enabledInstallmentCohorts"
                        :key="cohort.id"
                    >
                        {{ cohort.title }}
                    </p>
                    <Link href="/admin/courses" class="text-link"
                        >رفتن به تنظیمات مالی نوبت‌ها</Link
                    >
                </aside>
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="form.definition.is_published"
                        name="catalog_published"
                    />دوره در کاتالوگ و برای ثبت‌نام تازه منتشر باشد.</label
                >
                <label
                    v-if="priceChanged"
                    class="check-label"
                    data-catalog-price-review
                    ><input
                        type="checkbox"
                        v-model="form.price_reviewed"
                        :disabled="priceBlocked"
                    />تغییر قیمت از {{ money(course.price) }} به
                    {{ money(Number(form.definition.price) * 10) }} را فقط برای
                    خرید تازه تأیید می‌کنم.</label
                >
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="form.reviewed"
                        :disabled="!dirty"
                        name="catalog_reviewed"
                    />عنوان، توضیح، مرحله، قیمت و وضعیت انتشار همین فرم را بررسی
                    کرده‌ام و ثبت تغییرات را تأیید می‌کنم.</label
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
                        priceBlocked ||
                        (priceChanged && !form.price_reviewed)
                    "
                >
                    ثبت تغییرات دوره
                </button>
            </form>
        </section>
        <section
            v-if="changes?.data.length"
            class="glass panel-card"
            data-course-catalog-history
        >
            <h2>سابقه تغییرات</h2>
            <p class="muted">
                متن قبل و بعد فقط در مدیریت در دسترس است؛ بازکردن سابقه چیزی را
                برنمی‌گرداند یا تغییر نمی‌دهد.
            </p>
            <p v-for="change in changes.data" :key="change.number">
                <Link
                    :href="path + '/edit?change=' + change.number"
                    class="text-link"
                    >تغییر {{ fa(change.number) }}</Link
                >
                · {{ dateTime(change.recorded_at) }}
            </p>
            <Pagination :page="changes" />
            <p v-if="historyInvalid" class="notice">
                این سابقه قابل تأیید یا خواندن نیست؛ مشخصات جاری دوره تغییری
                نکرده است.
            </p>
            <template v-if="history">
                <h3>پیش از تغییر {{ fa(history.number) }}</h3>
                <CourseCatalogDefinition :definition="history.before" />
                <h3>پس از تغییر {{ fa(history.number) }}</h3>
                <CourseCatalogDefinition :definition="history.after" />
            </template>
        </section>
    </Shell>
</template>
