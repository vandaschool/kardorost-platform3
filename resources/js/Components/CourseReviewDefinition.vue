<script setup>
import { computed } from "vue";
import { fa } from "../dates";
const props = defineProps({ definition: Object });
const readable = computed(
    () =>
        typeof props.definition?.display_name === "string" &&
        typeof props.definition?.body === "string" &&
        Number.isInteger(props.definition?.rating) &&
        props.definition.rating >= 1 &&
        props.definition.rating <= 5,
);
</script>
<template>
    <div
        v-if="readable"
        class="form-stack course-review-text"
        data-course-review-definition
    >
        <strong>{{ definition.display_name }}</strong>
        <p>امتیاز {{ fa(definition.rating) }} از {{ fa(5) }}</p>
        <p class="lesson-text">{{ definition.body }}</p>
    </div>
    <p v-else class="muted">
        این نسخه قابل نمایش نیست؛ پیش از انتشار باید بررسی شود.
    </p>
</template>
<style>
.course-review-text {
    min-width: 0;
    overflow-wrap: anywhere;
}
</style>
