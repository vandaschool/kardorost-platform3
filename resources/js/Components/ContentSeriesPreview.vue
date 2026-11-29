<script setup>
defineProps({ slugs: { type: Array, default: () => [] } });
</script>
<template>
    <div v-if="slugs.length" data-content-series-preview>
        <p class="caption muted">ترتیب مقاله‌ها در این نسخه</p>
        <ol class="series-preview">
            <li v-for="(slug, index) in slugs" :key="index">
                <bdi dir="ltr">/journal/{{ slug }}</bdi>
            </li>
        </ol>
    </div>
</template>
<style scoped>
.series-preview {
    overflow-wrap: anywhere;
    padding-inline-start: 1.5rem;
    list-style-type: persian;
}
</style>
