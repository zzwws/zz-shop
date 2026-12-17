<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { IconPicker } from '@vben/common-ui';
import { ElInput } from 'element-plus';
import { requestClient } from '#/api/request';
import { resolveConfiguredIcon } from '#/utils/configured-icon';

const props = defineProps<{ modelValue?: string; menuId?: number }>();
const emit = defineEmits<{ 'update:modelValue': [value: string | undefined] }>();
let changedByUser = false;
const value = computed({
  // 仅转换预览，未主动修改时仍提交数据库原值。
  get: () => props.modelValue ? resolveConfiguredIcon(props.modelValue) : props.modelValue,
  set: (next) => {
    changedByUser = true;
    // 清空必须显式提交空串，不能与详情尚未加载的 undefined 混淆。
    emit('update:modelValue', next ?? '');
  },
});

/** 菜单列表经通用页面转换后不带图标，通过已有编辑接口回显；失败时不提交该字段。 */
onMounted(async () => {
  if (!props.menuId) return;
  try {
    const detail = await requestClient.get<{ menuRow: { icon: string } }>(
      '/system.menu/edit', { params: { id: props.menuId } },
    );
    if (!changedByUser && value.value === undefined && detail?.menuRow) {
      emit('update:modelValue', detail.menuRow.icon);
    }
  } catch {
    // 请求失败时保留 undefined，后端将保留原图标。
  }
});
</script>

<template>
  <IconPicker
    v-model="value"
    prefix="lucide"
    :auto-fetch-api="false"
    :input-component="ElInput"
    model-value-prop="modelValue"
    icon-slot="suffix"
    clearable
    class="w-full"
  />
</template>
