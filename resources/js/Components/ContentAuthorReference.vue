<script setup>
defineProps({
    modelValue: { type: String, default: "" },
    editable: Boolean,
    disabled: Boolean,
});
const emit = defineEmits(["update:modelValue"]);
</script>
<template>
    <label v-if="editable" data-content-author-editor>
        نشانی صفحهٔ نویسنده (اختیاری)
        <input
            name="content_author_slug"
            :value="modelValue"
            minlength="3"
            maxlength="80"
            pattern="[a-z0-9]+(-[a-z0-9]+)*"
            dir="ltr"
            :disabled="disabled"
            @input="emit('update:modelValue', $event.target.value)"
        />
        <span class="caption muted"
            >نشانی ثابتِ صفحه‌ای با نوع «معرفی نویسنده» را وارد کنید. برای
            انتشار مقاله، آن صفحه باید منتشر شده و نام نویسندهٔ مقاله هم وارد
            شده باشد.</span
        >
    </label>
    <p v-if="modelValue" class="caption" data-content-author-preview>
        صفحهٔ نویسنده: <bdi dir="ltr">/authors/{{ modelValue }}</bdi>
    </p>
</template>
