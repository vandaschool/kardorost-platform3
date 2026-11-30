<script setup>
import { money } from "../finance";
defineProps({ definition: Object });
const stages = ["", "خودشناسی شغلی", "تصمیم‌گیری شغلی", "بازنگری شغلی"];
</script>
<template>
    <div v-if="definition" class="form-stack" style="overflow-wrap: anywhere">
        <h3>{{ definition.title }}</h3>
        <p style="white-space: pre-wrap">{{ definition.description }}</p>
        <p>
            {{ stages[definition.stage] }} ·
            {{ definition.price ? money(definition.price) : "رایگان" }} ·
            {{ definition.is_published ? "منتشرشده" : "خصوصی" }}
        </p>
    </div>
</template>
