<script setup>
import { Link } from "@inertiajs/vue3";
import Icon from "./Icon.vue";
import { dateTime, providers } from "../dates";
defineProps({ session: Object });
</script>
<template>
    <section class="glass panel-card">
        <div class="section-heading">
            <h2>نزدیک‌ترین کلاس شما</h2>
        </div>
        <div class="simple-row">
            <span class="row-icon teal"><Icon name="Video" /></span>
            <div class="next-action-details">
                <strong data-next-session-title>{{ session.title }}</strong>
                <small
                    >{{ session.course_title }} ·
                    {{ session.cohort_title }}</small
                >
                <small
                    >{{ dateTime(session.starts_at) }} تا
                    {{ dateTime(session.ends_at) }}</small
                >
                <small
                    >{{ providers[session.provider] }} ·
                    {{
                        session.ongoing ? "در حال برگزاری" : "در برنامهٔ شما"
                    }}</small
                >
            </div>
        </div>
        <Link :href="session.url" class="btn secondary" data-next-session-link
            >مشاهده کلاس<Icon name="ArrowLeft" :size="17"
        /></Link>
    </section>
</template>
<style scoped>
.next-action-details {
    min-width: 0;
    overflow-wrap: anywhere;
}
.row-icon {
    flex-shrink: 0;
}
</style>
