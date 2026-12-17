<script lang="ts" setup>
import { computed } from 'vue';

import { VbenTiptapPreview } from '@vben/plugins/tiptap';

/**
 * 富文本只读预览（工单会话、群发列表共用）
 *
 * - 唯一可渲染的 HTML 来源是后端明确返回的 content_html（服务端已净化），
 *   不在这里自行拼接或对原始 content 做 v-html
 * - 未提供 content_html 时按纯文本插值显示并保留换行，兼容历史纯文本消息
 * - 默认预览高度 160px 会撑高表格每行，这里传 0 并自行约束长文/图/表不横向撑破表格
 */
const props = withDefaults(
  defineProps<{
    /** 纯文本内容（历史消息或未提供 HTML 时的兜底） */
    text?: string;
    /** 服务端净化的 HTML，仅在存在时使用 */
    html?: string;
  }>(),
  {
    text: '',
    html: '',
  },
);

/** 有服务端 HTML 就走富文本预览，否则按纯文本展示。 */
const hasHtml = computed(() => Boolean(props.html && props.html.trim()));
</script>

<template>
  <VbenTiptapPreview
    v-if="hasHtml"
    class="rich-text-preview"
    :content="html!"
    :min-height="0"
  />
  <span v-else class="rich-text-preview-text">{{ text }}</span>
</template>

<style scoped>
/* 纯文本兜底保留换行并允许长词断行，与列表列的自适应规则一致 */
.rich-text-preview-text {
  display: block;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  word-break: break-word;
}

/* 长文、图片、表格一律不横向撑破容器；表格内部仍可横向滚动 */
.rich-text-preview :deep(img) {
  max-width: 100%;
  height: auto;
}

.rich-text-preview :deep(table) {
  display: block;
  max-width: 100%;
  overflow-x: auto;
}

.rich-text-preview :deep(ul),
.rich-text-preview :deep(ol) {
  margin: 0;
  padding-left: 1.5rem;
}
</style>
