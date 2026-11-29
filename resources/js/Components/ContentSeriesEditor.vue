<script setup>
import { fa } from "../dates";
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    disabled: Boolean,
});
const emit = defineEmits(["update:modelValue"]);
function change(index, value) {
    emit(
        "update:modelValue",
        props.modelValue.map((slug, i) => (i === index ? value : slug)),
    );
}
function remove(index) {
    emit(
        "update:modelValue",
        props.modelValue.filter((_, i) => i !== index),
    );
}
function move(index, direction) {
    const slugs = [...props.modelValue];
    [slugs[index], slugs[index + direction]] = [
        slugs[index + direction],
        slugs[index],
    ];
    emit("update:modelValue", slugs);
}
</script>
<template>
    <fieldset
        :disabled="disabled"
        data-content-series-editor
        class="series-article-fields"
    >
        <legend>مقاله‌ها به ترتیب مطالعه</legend>
        <p class="caption muted">
            تا چهل مقاله انتخاب کنید. نشانی ثابت مقالهٔ مجله را وارد کنید؛ برای
            انتشار مجموعه، همهٔ مقاله‌ها باید منتشر شده باشند. ترتیب در نسخهٔ
            مجموعه ثابت می‌ماند؛ متن هر مقاله از آخرین انتشار عمومی آن خوانده
            می‌شود.
        </p>
        <div
            v-for="(slug, index) in modelValue"
            :key="index"
            data-series-article-row
        >
            <label
                >نشانی مقالهٔ
                {{ fa(index + 1) }}
                <input
                    :name="'content_series_article_' + index"
                    :value="slug"
                    dir="ltr"
                    minlength="3"
                    maxlength="80"
                    pattern="[a-z0-9]+(-[a-z0-9]+)*"
                    required
                    @input="change(index, $event.target.value)"
                />
            </label>
            <div class="series-article-controls">
                <button
                    type="button"
                    class="btn secondary"
                    :disabled="disabled || index === 0"
                    :data-series-up="index"
                    :aria-label="'بردن مقالهٔ ' + fa(index + 1) + ' به بالا'"
                    @click="move(index, -1)"
                >
                    بالاتر
                </button>
                <button
                    type="button"
                    class="btn secondary"
                    :disabled="disabled || index === modelValue.length - 1"
                    :data-series-down="index"
                    :aria-label="'بردن مقالهٔ ' + fa(index + 1) + ' به پایین'"
                    @click="move(index, 1)"
                >
                    پایین‌تر
                </button>
                <button
                    type="button"
                    class="btn secondary"
                    :data-series-remove="index"
                    :aria-label="
                        'برداشتن مقالهٔ ' + fa(index + 1) + ' از مجموعه'
                    "
                    @click="remove(index)"
                >
                    برداشتن از مجموعه
                </button>
            </div>
        </div>
        <button
            type="button"
            class="btn secondary"
            data-series-add
            :disabled="disabled || modelValue.length >= 40"
            @click="emit('update:modelValue', [...modelValue, ''])"
        >
            افزودن مقاله
        </button>
    </fieldset>
</template>
<style scoped>
.series-article-fields {
    min-width: 0;
    padding: 1rem;
    border: 1px solid var(--line);
    border-radius: 16px;
}
.series-article-controls {
    display: flex;
    gap: 0.5rem;
    flex-wrap: wrap;
    margin-block: 0.5rem 1rem;
}
</style>
