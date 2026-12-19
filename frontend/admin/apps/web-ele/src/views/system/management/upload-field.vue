<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 图片上传表单字段（用户头像、LOGO、favicon 等单图字段共用）
 *
 * - 上传走 POST /system.upload/upload（multipart 字段 file；type 仅 logo_image/favicon 品牌图片场景传）
 * - 表单值保存通用相对路径（接口返回的 data.url），预览用 data.full_url 或经上传配置 prefix 拼接
 * - 支持从素材库选择（POST /system.upload/files，仅图片且按上传人隔离）
 * - 输入框可直接粘贴路径/完整地址（后端 zz_safe_file_path 兜底校验）
 */
import { computed, ref, watch } from 'vue';

import { ElButton, ElDialog, ElImage, ElInput, ElMessage } from 'element-plus';

import {
  fetchUploadFiles,
  toFileUrl,
  uploadSystemFile,
} from '#/api/system';

interface Props {
  /** 双向绑定的表单值（通用相对路径，vben form 注入） */
  modelValue?: string;
  /** 是否禁用 */
  disabled?: boolean;
  /** 原生 file 控件的 accept 属性 */
  accept?: string;
  /** 品牌图片标识（仅 logo_image/favicon 需要） */
  type?: string;
  /** 业务上传目录：commodity商品封面 / pay支付图标 / avatar头像，空走 common */
  folder?: string;
  /** 字段提示说明 */
  tip?: string;
}

const props = withDefaults(defineProps<Props>(), {
  accept: 'image/png,image/jpeg,image/gif,image/x-icon,image/webp',
  disabled: false,
  // 文件路径由 vben form 注入，无预置值
  modelValue: undefined,
  tip: '',
  type: '',
  folder: '',
});

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
}>();

const uploading = ref(false);
const previewUrl = ref('');
const selectedPreview = ref<{ path: string; url: string }>();

/** 新上传或素材库选图优先用服务端地址；回显走路径解析，忽略已过时的异步结果。 */
watch(
  () => props.modelValue,
  async (path, _previous, onCleanup) => {
    let stale = false;
    onCleanup(() => { stale = true; });
    const selected = selectedPreview.value;
    const url = selected && path === selected.path ? selected.url : await toFileUrl(path ?? '');
    if (!stale) previewUrl.value = url;
  },
  { immediate: true },
);

/** 素材库弹窗状态 */
const materialVisible = ref(false);
const materialKeyword = ref('');
const materialItems = ref<any[]>([]);
const materialPage = ref(1);
const materialTotal = ref(0);
const materialLoading = ref(false);
const pageSize = 18;

/** 已选值（读写透传给 vben form） */
const inner = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value ?? ''),
});

/** 上传文件：成功后表单值存通用相对路径（data.url） */
async function handleFileChange(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  // 先清空原生值，同一文件再次选择仍能触发 change
  input.value = '';
  if (!file) {
    return;
  }
  uploading.value = true;
  try {
    // folder 优先于品牌 type：业务字段分目录存放，品牌图仍走原标识
    const result = await uploadSystemFile(file, props.folder || props.type || undefined);
    // 保留本次上传所在存储的访问地址，不用当前全局配置重新猜测。
    selectedPreview.value = result?.url && result.full_url
      ? { path: result.url, url: result.full_url }
      : undefined;
    emit('update:modelValue', result?.url ?? '');
    ElMessage.success($t('system.uploadedSuccessfully'));
  } catch {
    // 失败提示由全局拦截器统一弹出，这里保持原值不变
  } finally {
    uploading.value = false;
  }
}

/** 打开素材库（首次加载由弹窗 open 事件触发，避免重复加载） */
function openMaterial() {
  materialVisible.value = true;
}

/** 弹窗打开时回到第一页并加载 */
function handleMaterialOpen() {
  materialPage.value = 1;
  loadMaterial();
}

/** 加载素材库图片列表（仅图片，按上传人隔离由后端控制） */
async function loadMaterial() {
  materialLoading.value = true;
  try {
    const result = await fetchUploadFiles({
      limit: pageSize,
      page: materialPage.value,
      search: { original_name: materialKeyword.value.trim() },
    });
    const items = result?.items ?? [];
    // 后端未给 full_url 的记录经上传配置 prefix 拼预览地址
    for (const item of items) {
      item.showUrl = item.full_url || (await toFileUrl(item.url));
    }
    materialItems.value = items;
    materialTotal.value = Number(result?.total ?? 0);
  } finally {
    materialLoading.value = false;
  }
}

/** 选择素材：表单值取记录的通用相对路径 */
function pickMaterial(item: any) {
  selectedPreview.value = item.url && item.showUrl
    ? { path: item.url, url: item.showUrl }
    : undefined;
  if (item.url === props.modelValue && selectedPreview.value) {
    previewUrl.value = selectedPreview.value.url;
  }
  emit('update:modelValue', item.url ?? '');
  materialVisible.value = false;
}

/** 清空已选值 */
function clearValue() {
  emit('update:modelValue', '');
}
</script>

<template>
  <div class="w-full">
    <div class="flex items-center gap-2">
      <ElInput
        v-model="inner"
        :disabled="disabled"
        :placeholder="$t('system.uploadAFileOrPasteItsPath')"
        clearable
      />
      <template v-if="!disabled">
        <label
          class="inline-flex h-8 shrink-0 cursor-pointer items-center rounded-sm border border-solid border-border px-3 text-sm hover:opacity-80"
        >
          {{ uploading ? $t('system.uploading') : $t('system.upload') }}
          <input
            :accept="accept"
            class="hidden"
            type="file"
            @change="handleFileChange"
          />
        </label>
        <ElButton :disabled="uploading" @click="openMaterial">{{ $t('system.mediaLibrary') }}</ElButton>
        <ElButton :disabled="!modelValue" @click="clearValue">{{ $t('system.clear') }}</ElButton>
      </template>
    </div>
    <div v-if="previewUrl" class="mt-2">
      <ElImage
        :preview-src-list="[previewUrl]"
        :src="previewUrl"
        class="h-16 w-16 rounded-sm border border-solid border-border"
        fit="cover"
      />
    </div>
    <div v-if="tip" class="mt-1 text-xs text-muted-foreground">{{ tip }}</div>

    <ElDialog
      v-model="materialVisible"
      :title="$t('system.mediaLibrary')"
      width="720px"
      @open="handleMaterialOpen"
    >
      <div class="mb-3 flex items-center gap-2">
        <ElInput
          v-model="materialKeyword"
          :placeholder="$t('system.searchByOriginalFilename')"
          clearable
          class="w-60"
          @keyup.enter="materialPage = 1; loadMaterial()"
        />
        <ElButton type="primary" @click="materialPage = 1; loadMaterial()">
          {{ $t('system.search') }}
        </ElButton>
        <span class="ml-auto text-xs text-muted-foreground">
          {{ $t('system.materialCount', { total: materialTotal, page: materialPage }) }}
        </span>
      </div>
      <div
        v-loading="materialLoading"
        class="grid max-h-96 grid-cols-6 gap-2 overflow-auto"
      >
        <div
          v-for="item in materialItems"
          :key="item.id"
          :title="item.original_name"
          class="cursor-pointer rounded-sm border border-solid border-border p-1 hover:border-primary"
          @click="pickMaterial(item)"
        >
          <ElImage
            :src="item.showUrl"
            :alt="item.original_name"
            class="h-20 w-full"
            fit="cover"
            lazy
          />
          <div class="mt-1 truncate text-center text-xs">
            {{ item.original_name }}
          </div>
        </div>
        <div
          v-if="!materialLoading && materialItems.length === 0"
          class="col-span-6 py-10 text-center text-sm text-muted-foreground"
        >
          {{ $t('system.noImages') }}
        </div>
      </div>
      <div class="mt-3 flex justify-end gap-2">
        <ElButton
          :disabled="materialPage <= 1"
          @click="materialPage--; loadMaterial()"
        >
          {{ $t('system.previous') }}
        </ElButton>
        <ElButton
          :disabled="materialPage * pageSize >= materialTotal"
          @click="materialPage++; loadMaterial()"
        >
          {{ $t('system.next') }}
        </ElButton>
      </div>
    </ElDialog>
  </div>
</template>
