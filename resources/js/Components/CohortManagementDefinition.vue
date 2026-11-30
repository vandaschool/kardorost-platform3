<script setup>
import { fa, dateTime } from "../dates";
defineProps({ definition: Object });
const formats = { live: "زنده", recorded: "ضبط‌شده", hybrid: "ترکیبی" };
</script>
<template>
    <div v-if="definition" class="form-stack" style="overflow-wrap: anywhere">
        <h3>{{ definition.title }}</h3>
        <p>
            {{ formats[definition.format] }} · ظرفیت
            {{ fa(definition.capacity) }} ·
            {{ definition.registration_open ? "ثبت‌نام باز" : "ثبت‌نام بسته" }}
        </p>
        <p>شروع: {{ dateTime(definition.starts_at) }}</p>
    </div>
    <p v-else class="muted">پیش از ساخت، این نوبت وجود نداشت.</p>
</template>
