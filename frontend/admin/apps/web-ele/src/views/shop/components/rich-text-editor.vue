<script lang="ts" setup>
import type { JSONContent } from '@tiptap/core';

import { computed, ref } from 'vue';

import { VbenTiptap } from '@vben/plugins/tiptap';

/**
 * 富文本编辑器（商品描述、工单回复、消息群发、店铺公告共用）
 *
 * - 直接复用 @vben/plugins/tiptap 的 VbenTiptap，工具栏自带加粗/斜体/标题/列表/链接等按钮；
 *   双向绑定 HTML 字符串，由后端统一净化
 * - 不接入图片上传链路：已有图片按编辑器自身能力展示，不新增上传按钮，
 *   避免与既有上传权限体系重复
 * - 空内容判定走编辑器自身的文档结构（含图片等非文本节点），而不是只剥离标签后看文本：
 *   只有空段落、空列表时才视为未填写；真正的空值仍由后端复核
 */
const props = withDefaults(
  defineProps<{
    /** 编辑高度下限，默认 180px 适配对话框内表单与小屏 */
    minHeight?: number;
    /** 编辑高度上限，默认 280px，避免对话框内容过长 */
    maxHeight?: number;
    /** 占位提示文案 */
    placeholder?: string;
    /** 是否允许预览（对话框内通常关闭，减少层级嵌套） */
    previewable?: boolean;
  }>(),
  {
    minHeight: 180,
    maxHeight: 280,
    placeholder: '输入内容，支持加粗、列表和链接',
    previewable: false,
  },
);

const model = defineModel<string>({ default: '' });

/** 编辑器最近一次输出的文档结构；编辑器尚未同步时为空。 */
const latestDocument = ref<JSONContent | null>(null);

/** 递归判断文档里是否存在文本、图片等有意义的节点（空段落、空列表项不算）。 */
function hasMeaningfulNode(node: JSONContent): boolean {
  if (String(node.text ?? '').trim()) return true;
  if (node.type === 'image' || node.type === 'table' || node.type === 'horizontalRule') return true;
  return (node.content ?? []).some(hasMeaningfulNode);
}

/** 判断 HTML 是否不含任何元素标签（只剩空白或纯文本）。 */
function hasNoElement(html: string): boolean {
  const text = html.replace(/<[^>]*>/g, '');
  return text.trim() === '' && !/<(img|table|hr)\b/i.test(html);
}

/** 编辑器输出无任何有意义内容时视为空；优先用文档结构，未同步时退化为按 HTML 判断。 */
const isEmpty = computed(() => {
  if (!model.value || !model.value.trim()) return true;
  if (latestDocument.value) return !hasMeaningfulNode(latestDocument.value);
  return hasNoElement(model.value);
});

/** 回显内容变化（如重新打开对话框）时清掉旧文档结构，避免沿用上一次的判定。 */
function syncDocument(json: JSONContent) {
  latestDocument.value = json;
}

defineExpose({ isEmpty });
</script>

<template>
  <div class="rich-text-editor w-full min-w-0">
    <VbenTiptap
      v-model="model"
      :max-height="maxHeight"
      :min-height="minHeight"
      :placeholder="placeholder"
      :previewable="previewable"
      @change="(payload) => syncDocument(payload.json)"
    />
  </div>
</template>
