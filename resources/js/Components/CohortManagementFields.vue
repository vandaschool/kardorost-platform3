<script setup>
import { computed } from "vue";
import JalaliDateInput from "./JalaliDateInput.vue";
const props = defineProps({
    definition: Object,
    minimumCapacity: { type: Number, default: 1 },
});
const date = computed(() => props.definition.starts_at?.split("T")[0] || "");
const time = computed(() => props.definition.starts_at?.split("T")[1] || "");
function changeDate(value) {
    props.definition.starts_at = value ? value + "T" + time.value : "";
}
function changeTime(value) {
    props.definition.starts_at =
        date.value + "T" + (value.length === 5 ? value + ":00" : value);
}
</script>
<template>
    <label
        >عنوان نوبت<input
            v-model="definition.title"
            name="cohort_title"
            required
            minlength="3"
            maxlength="150"
    /></label>
    <label
        >شیوه برگزاری<select v-model="definition.format" name="cohort_format">
            <option value="live">زنده</option>
            <option value="recorded">ضبط‌شده</option>
            <option value="hybrid">ترکیبی</option>
        </select></label
    >
    <label
        >ظرفیت کل<input
            v-model="definition.capacity"
            name="cohort_capacity"
            type="number"
            :min="minimumCapacity"
            max="10000"
            step="1"
            required
    /></label>
    <label
        >تاریخ شروع، اختیاری<JalaliDateInput
            :model-value="date"
            @update:model-value="changeDate"
            label="شروع نوبت"
    /></label>
    <label
        >ساعت شروع به وقت تهران<input
            type="time"
            step="1"
            name="cohort_start_time"
            :value="time"
            :disabled="!date"
            :required="!!date"
            @input="changeTime($event.target.value)"
    /></label>
    <p class="caption muted">
        اگر تاریخ انتخاب کرده‌اید، ساعت را هم مشخص کنید. این زمان، شروع نوبت را
        معرفی می‌کند و جلسه یا لینک ورود نمی‌سازد.
    </p>
    <label class="check-label"
        ><input
            type="checkbox"
            v-model="definition.registration_open"
            name="cohort_registration_open"
        />ثبت‌نام تازه این نوبت باز باشد.</label
    >
</template>
