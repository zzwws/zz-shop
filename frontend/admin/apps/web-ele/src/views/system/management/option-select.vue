<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 远程下拉选项组件（数据源 GET /system.option/index，data 直接为 [{value, name}] 数组）
 *
 * 用于表单/搜索里的角色、部门、岗位、上级账号选择：
 * - 支持通过 watchState + watchKey 联动加载（如岗位按所选部门过滤）
 * - 挂载时带 include 参数回显已选值（编辑时选中项不在当前页也能显示名称）
 * - 联动字段变化后重载选项，若当前值不在新选项中则清空（如切换部门后清空岗位）
 */
import { computed, onMounted, ref, watch } from 'vue';

import { ElSelectV2 } from 'element-plus';

import { fetchSystemOption } from '#/api/system';

interface Props {
  /** 双向绑定的选中值（vben form 注入） */
  modelValue?: any;
  /** 是否禁用 */
  disabled?: boolean;
  /** 是否可清空 */
  clearable?: boolean;
  /** 选项附加查询参数（include/exclude_id/dept_id/pid_mode/scope） */
  optionParams?: Record<string, any>;
  /** 占位提示 */
  placeholder?: string;
  /** 选项类型 admin|role|dept|post */
  type: string;
  /** 表单值镜像对象（与 form-drawer 的 formState 同源），配合 watchKey 做联动 */
  watchState?: null | Record<string, any>;
  /** 需要联动监听的表单字段名（如 dept） */
  watchKey?: string;
  /** 联动值作为请求参数名传入（缺省与 watchKey 相同，如表单字段 dept 对应参数 dept_id） */
  watchParam?: string;
}

const props = withDefaults(defineProps<Props>(), {
  clearable: true,
  disabled: false,
  // 选中值由 vben form 注入，无预置值
  modelValue: undefined,
  optionParams: () => ({}),
  placeholder: '',
  watchKey: '',
  watchParam: '',
  watchState: null,
});

const emit = defineEmits<{
  (e: 'update:modelValue', value: any): void;
}>();

const options = ref<{ label: string; value: any }[]>([]);
const loading = ref(false);

/** 双向绑定透传（vben form 经 componentField 注入 modelValue 与 onUpdate:modelValue） */
const inner = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value),
});

/** 加载选项列表；编辑时带 include 回显，联动时带联动字段值过滤 */
let requestVersion = 0;
/** 按关键字查询服务端，版本号防止较慢的旧请求覆盖新搜索结果。 */
async function loadOptions(keyword = '') {
  const version = ++requestVersion;
  loading.value = true;
  try {
    const params: Record<string, any> = { ...props.optionParams, keyword, limit: 50 };
    const current = props.modelValue;
    if (current !== undefined && current !== null && current !== '') {
      params.include = String(current);
    }
    if (props.watchState && props.watchKey) {
      params[props.watchParam || props.watchKey] =
        props.watchState[props.watchKey] ?? 0;
    }
    const list = await fetchSystemOption(props.type, params);
    if (version !== requestVersion) return;
    options.value = (list ?? []).map((item) => ({
      label: item.name,
      value: item.value,
    }));
    // 联动加载后旧值不在新选项里（如部门切换后原岗位已失效），清空避免提交脏值
    if (
      props.watchKey &&
      current !== undefined &&
      current !== null &&
      current !== '' &&
      !options.value.some((item) => item.value === current)
    ) {
      emit('update:modelValue', undefined);
    }
  } finally {
    if (version === requestVersion) loading.value = false;
  }
}

/** 联动字段变化时重载选项 */
watch(
  () => (props.watchState && props.watchKey ? props.watchState[props.watchKey] : undefined),
  (next, prev) => {
    if (next !== prev) {
      loadOptions();
    }
  },
);

onMounted(() => loadOptions());
</script>

<template>
  <ElSelectV2
    v-model="inner"
    :clearable="clearable"
    :disabled="disabled"
    :loading="loading"
    :options="options"
    :placeholder="placeholder || $t('system.pleaseSelect')"
    :remote-method="loadOptions"
    filterable
    remote
  />
</template>
