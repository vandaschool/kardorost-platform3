<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import Shell from "../Layouts/Shell.vue";
import Pagination from "../Components/Pagination.vue";
import CourseFaqDefinition from "../Components/CourseFaqDefinition.vue";
import { fa, dateTime } from "../dates";
const props = defineProps({
    course: Object,
    faq: Object,
    currentItems: Array,
    history: Object,
    versions: Object,
    withdrawals: Object,
});
const copy = () => (props.faq?.draft ?? []).map((item) => ({ ...item }));
const draft = useForm({ revision: props.faq?.revision ?? 0, items: copy() });
const saved = ref(JSON.stringify(draft.items));
const dirty = computed(() => saved.value !== JSON.stringify(draft.items));
const publish = useForm({
    revision: props.faq?.revision ?? 0,
    reviewed: false,
});
const availability = useForm({
    revision: props.faq?.revision ?? 0,
    available: !props.faq?.available,
    reviewed: false,
    reason: "",
});
const path = computed(() => "/admin/course-faqs/" + props.course.id);
watch(
    () => [props.course.id, props.faq?.revision],
    () => {
        draft.revision = props.faq?.revision ?? 0;
        draft.items = copy();
        saved.value = JSON.stringify(draft.items);
        publish.revision = draft.revision;
        publish.reviewed = false;
        availability.revision = draft.revision;
        availability.available = !props.faq?.available;
        availability.reviewed = false;
        availability.reason = "";
        draft.clearErrors();
        publish.clearErrors();
        availability.clearErrors();
    },
);
watch(dirty, () => {
    publish.reviewed = false;
});
function move(index, offset) {
    const other = index + offset;
    if (other < 0 || other >= draft.items.length) return;
    [draft.items[index], draft.items[other]] = [
        draft.items[other],
        draft.items[index],
    ];
}
</script>
<template>
    <Head :title="'پرسش‌های متداول: ' + course.title" />
    <Shell title="پرسش‌های متداول دوره" role="admin">
        <Link href="/admin/course-faqs" class="text-link">فهرست دوره‌ها</Link>
        <section class="page-intro">
            <div>
                <h1>{{ course.title }}</h1>
                <p class="muted">
                    پرسش‌ها فقط پس از بررسی و انتشار نمایش داده می‌شوند. متن‌ها
                    ساده‌اند؛ کد HTML اجرا نمی‌شود.
                </p>
            </div>
        </section>
        <p v-if="!course.is_published" class="notice">
            دوره خصوصی است؛ پرسش‌های منتشرشده تا انتشار خود دوره در صفحه عمومی
            نمایش ندارند.
        </p>
        <a v-else :href="'/catalog/' + course.slug" class="text-link"
            >صفحه عمومی دوره</a
        >
        <section class="glass panel-card">
            <h2>پیش‌نویس خصوصی</h2>
            <p class="muted">
                تا ۲۰ پرسش و پاسخ، با ترتیب دلخواه. ذخیره، انتشار قبلی را عوض
                نمی‌کند.
            </p>
            <p v-if="faq && faq.draft === null" class="notice">
                پیش‌نویس قبلی قابل خواندن نیست؛ متن معتبر تازه ذخیره کنید.
                انتشار قبلی محفوظ است.
            </p>
            <form
                class="form-stack"
                data-faq-draft
                @submit.prevent="
                    draft.post(path + '/draft', { preserveScroll: true })
                "
            >
                <fieldset
                    v-for="(item, index) in draft.items"
                    :key="index"
                    class="form-stack"
                    data-faq-item
                    style="min-width: 0"
                >
                    <legend>پرسش {{ fa(index + 1) }}</legend>
                    <label
                        >پرسش<input
                            v-model="item.question"
                            :name="'question_' + index"
                            required
                            minlength="3"
                            maxlength="300"
                    /></label>
                    <label
                        >پاسخ<textarea
                            v-model="item.answer"
                            :name="'answer_' + index"
                            required
                            minlength="3"
                            maxlength="4000"
                            rows="4"
                        ></textarea>
                    </label>
                    <div class="button-row">
                        <button
                            type="button"
                            class="btn secondary"
                            data-faq-up
                            :disabled="index === 0"
                            :aria-label="'بالا بردن پرسش ' + fa(index + 1)"
                            @click="move(index, -1)"
                        >
                            بالاتر
                        </button>
                        <button
                            type="button"
                            class="btn secondary"
                            data-faq-down
                            :disabled="index === draft.items.length - 1"
                            :aria-label="'پایین بردن پرسش ' + fa(index + 1)"
                            @click="move(index, 1)"
                        >
                            پایین‌تر
                        </button>
                        <button
                            type="button"
                            class="btn secondary"
                            data-faq-remove
                            :aria-label="'حذف پرسش ' + fa(index + 1)"
                            @click="draft.items.splice(index, 1)"
                        >
                            حذف
                        </button>
                    </div>
                </fieldset>
                <button
                    type="button"
                    class="btn secondary"
                    data-faq-add
                    :disabled="draft.items.length >= 20"
                    @click="draft.items.push({ question: '', answer: '' })"
                >
                    افزودن پرسش
                </button>
                <p
                    v-for="(error, key) in draft.errors"
                    :key="key"
                    class="error"
                >
                    {{ error }}
                </p>
                <button class="btn primary" :disabled="draft.processing">
                    ذخیره خصوصی
                </button>
            </form>
        </section>
        <section class="glass panel-card" data-faq-saved>
            <h2>متن ذخیره‌شده برای بررسی</h2>
            <p v-if="dirty" class="notice">
                تغییر ذخیره‌نشده دارید؛ پیش از انتشار، ذخیره و متن تازه را بررسی
                کنید.
            </p>
            <CourseFaqDefinition :items="faq?.draft" />
            <form
                class="form-stack"
                data-faq-publish
                @submit.prevent="
                    publish.post(path + '/publish', { preserveScroll: true })
                "
            >
                <label class="check-label"
                    ><input
                        type="checkbox"
                        v-model="publish.reviewed"
                        :disabled="dirty || !faq?.draft?.length"
                    />متن ذخیره‌شده و ترتیب پرسش‌ها را بررسی کرده‌ام و انتشار آن
                    را تأیید می‌کنم.</label
                >
                <p
                    v-for="(error, key) in publish.errors"
                    :key="key"
                    class="error"
                >
                    {{ error }}
                </p>
                <button
                    class="btn primary"
                    :disabled="
                        publish.processing ||
                        dirty ||
                        !publish.reviewed ||
                        !faq?.draft?.length
                    "
                >
                    انتشار نسخه تازه
                </button>
            </form>
        </section>
        <section
            v-if="faq?.current_version"
            class="glass panel-card"
            data-faq-current
        >
            <h2>نسخه منتشرشده {{ fa(faq.current_version) }}</h2>
            <p class="muted">
                {{
                    faq.available
                        ? "نمایش باز است؛ خود دوره هم باید منتشرشده باشد."
                        : "نمایش این نسخه بسته است."
                }}
            </p>
            <CourseFaqDefinition :items="currentItems" />
            <form
                class="form-stack"
                data-faq-availability
                @submit.prevent="
                    availability.post(path + '/availability', {
                        preserveScroll: true,
                    })
                "
            >
                <label v-if="faq.available"
                    >دلیل خصوصی بستن نمایش<textarea
                        v-model="availability.reason"
                        name="faq_reason"
                        required
                        minlength="3"
                        maxlength="2000"
                        rows="3"
                    ></textarea>
                </label>
                <label v-else class="check-label"
                    ><input
                        type="checkbox"
                        v-model="availability.reviewed"
                    />همین نسخه منتشرشده را دوباره بررسی کرده‌ام و بازگرداندن
                    نمایش آن را تأیید می‌کنم.</label
                >
                <p
                    v-for="(error, key) in availability.errors"
                    :key="key"
                    class="error"
                >
                    {{ error }}
                </p>
                <button
                    class="btn secondary"
                    :disabled="
                        availability.processing ||
                        (!faq.available &&
                            (!availability.reviewed || !currentItems))
                    "
                >
                    {{
                        faq.available
                            ? "بستن نمایش عمومی"
                            : "بازگرداندن نمایش همین نسخه"
                    }}
                </button>
            </form>
        </section>
        <section v-if="versions?.data.length" class="glass panel-card">
            <h2>سابقه انتشار</h2>
            <p v-for="version in versions.data" :key="version.number">
                <Link
                    :href="path + '?version=' + version.number"
                    class="text-link"
                    >نسخه {{ fa(version.number) }}</Link
                >
                · {{ dateTime(version.published_at) }}
            </p>
            <Pagination :page="versions" />
            <template v-if="history"
                ><h3>متن نسخه {{ fa(history.number) }}</h3>
                <CourseFaqDefinition :items="history.items"
            /></template>
        </section>
        <section v-if="withdrawals?.data.length" class="glass panel-card">
            <h2>سابقه خصوصی بستن نمایش</h2>
            <article v-for="row in withdrawals.data" :key="row.faq_revision">
                <p>
                    نسخه {{ fa(row.public_version) }} ·
                    {{ dateTime(row.created_at) }}
                </p>
                <p style="white-space: pre-wrap; overflow-wrap: anywhere">
                    {{ row.reason }}
                </p>
            </article>
            <Pagination :page="withdrawals" />
        </section>
    </Shell>
</template>
