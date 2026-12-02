<script setup>
import { Link } from "@inertiajs/vue3";
import Icon from "./Icon.vue";
import { dateTime, providers } from "../dates";
defineProps({
    consultation: { type: Object, required: true },
    participantName: { type: String, required: true },
});
</script>
<template>
    <section class="glass panel-card">
        <div class="section-heading"><h2>جلسهٔ مشاورهٔ بعدی شما</h2></div>
        <div class="simple-row">
            <span class="row-icon teal"><Icon name="CalendarDays" /></span>
            <div class="next-action-details">
                <strong data-next-consultation-title
                    >با {{ participantName }}</strong
                >
                <small
                    >{{ dateTime(consultation.starts_at) }} تا
                    {{ dateTime(consultation.ends_at) }}</small
                >
                <small
                    >{{ providers[consultation.provider] }} ·
                    {{
                        consultation.ongoing ? "در حال برگزاری" : "رزرو قطعی"
                    }}</small
                >
            </div>
        </div>
        <Link
            :href="consultation.url"
            class="btn secondary"
            data-next-consultation-link
            >جزئیات رزرو<Icon name="ArrowLeft" :size="17"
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
