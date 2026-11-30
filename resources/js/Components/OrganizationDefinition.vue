<script setup>
defineProps({ definition: Object });
</script>
<template>
    <div v-if="definition" class="form-stack" style="overflow-wrap: anywhere">
        <h3>{{ definition.name }}</h3>
        <p>
            {{ definition.type === "university" ? "دانشگاه" : "شرکت" }} ·
            {{ definition.status === "active" ? "فعال" : "معلق" }}
        </p>
    </div>
</template>
