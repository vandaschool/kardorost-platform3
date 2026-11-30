<script setup>
defineProps({ items: Array });
</script>
<template>
    <div v-if="items?.length" class="form-stack" data-faq-definition>
        <details
            v-for="(item, index) in items"
            :key="index"
            class="panel-card glass"
        >
            <summary style="overflow-wrap: anywhere">
                {{ item.question }}
            </summary>
            <p style="white-space: pre-wrap; overflow-wrap: anywhere">
                {{ item.answer }}
            </p>
        </details>
    </div>
    <p v-else class="muted">متن قابل نمایش وجود ندارد.</p>
</template>
