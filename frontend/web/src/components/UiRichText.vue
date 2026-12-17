<script setup>
// 只接收 API 明确提供且已净化的 HTML；普通消息仍按文本渲染，不推断其中的标签。
defineProps({
    html: { type: String, default: '' },
    text: { type: String, default: '' },
});
</script>

<template>
    <div class="shop-rich-text">
        <div v-if="html" class="rich-html" v-html="html"></div>
        <div v-else class="rich-plain">{{ text }}</div>
    </div>
</template>

<style scoped>
.shop-rich-text { min-width: 0; overflow-wrap: anywhere; white-space: normal; }
.rich-plain { white-space: pre-wrap; }
.rich-html > :deep(:first-child) { margin-top: 0; }
.rich-html > :deep(:last-child) { margin-bottom: 0; }
.rich-html :deep(a) { text-decoration: underline; text-underline-offset: 2px; }
.rich-html :deep(img) { max-width: 100%; height: auto; }
.rich-html :deep(pre) { overflow: auto; }
.rich-html :deep(table) { display: block; max-width: 100%; overflow: auto; border-collapse: collapse; }
.rich-html :deep(th), .rich-html :deep(td) { padding: 4px 8px; border: 1px solid currentColor; }
</style>
