<script setup>
import { computed, watch } from "vue";
import { router, useForm } from "@inertiajs/vue3";
const props = defineProps({ course: Object, coaches: Array });
const selected = () =>
    props.course.coach_id == null ? "" : String(props.course.coach_id);
const form = useForm({
    coach_id: selected(),
    revision: props.course.coach_assignment?.revision ?? 0,
    fingerprint: props.course.coach_assignment?.fingerprint ?? "",
    reviewed: false,
});
const current = computed(() =>
    props.coaches.find((coach) => coach.id === props.course.coach_id),
);
const missingCurrent = computed(
    () => props.course.coach_id != null && !current.value,
);
watch(
    () => form.coach_id,
    () => {
        form.reviewed = false;
    },
);
watch(
    () => [
        props.course.coach_id,
        props.course.coach_assignment?.revision,
        props.course.coach_assignment?.fingerprint,
    ],
    () => {
        form.coach_id = selected();
        form.revision = props.course.coach_assignment?.revision ?? 0;
        form.fingerprint = props.course.coach_assignment?.fingerprint ?? "";
        form.reviewed = false;
    },
);
function save() {
    form.transform((data) => ({
        ...data,
        coach_id: data.coach_id === "" ? null : Number(data.coach_id),
    })).patch(`/admin/courses/${props.course.id}/coach`, {
        preserveScroll: true,
        onSuccess: () => {
            form.reviewed = false;
        },
    });
}
</script>
<template>
    <details class="coach-assignment" :data-course-coach-editor="course.id">
        <summary>
            مربی دوره:
            {{
                current?.name ||
                (course.coach_id == null
                    ? "بدون مربی"
                    : "انتخاب قبلی خارج از فهرست فعال")
            }}
        </summary>
        <p v-if="!course.coach_assignment?.available" class="muted caption">
            تعیین مربی فعلاً در دسترس نیست.
        </p>
        <form
            v-else
            class="form-stack"
            :data-coach-assignment="course.id"
            @submit.prevent="save"
        >
            <label
                >مربی این دوره<select
                    v-model="form.coach_id"
                    name="course_coach_id"
                >
                    <option value="">بدون مربی</option>
                    <option
                        v-if="missingCurrent"
                        :value="String(course.coach_id)"
                    >
                        انتخاب قبلی (در فهرست مربی‌های فعال نیست)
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
            <p class="muted caption">
                با ثبت انتخاب، دسترسی مربی به مدیریت آموزش این دوره بر اساس مربی
                تازه بررسی می‌شود.
            </p>
            <label class="check-label"
                ><input
                    v-model="form.reviewed"
                    name="course_coach_reviewed"
                    type="checkbox"
                    required
                />انتخاب مربی این دوره را بررسی کردم.</label
            >
            <p
                v-for="(error, key) in form.errors"
                :key="key"
                class="field-error"
                role="alert"
            >
                {{ error }}
            </p>
            <div class="button-row">
                <button
                    class="btn secondary"
                    :disabled="form.processing || !form.reviewed"
                >
                    ثبت انتخاب مربی
                </button>
                <button
                    v-if="Object.keys(form.errors).length"
                    type="button"
                    class="btn secondary"
                    :disabled="form.processing"
                    @click="
                        router.reload({ onSuccess: () => form.clearErrors() })
                    "
                >
                    تازه‌سازی و بررسی دوباره
                </button>
            </div>
        </form>
    </details>
</template>
<style scoped>
.coach-assignment {
    width: 100%;
    border-top: 1px solid var(--line);
    padding-block: 12px;
}
summary {
    cursor: pointer;
    overflow-wrap: anywhere;
}
form {
    margin-top: 14px;
    min-width: 0;
}
.check-label {
    gap: 8px;
}
.check-label input {
    flex-shrink: 0;
}
</style>
