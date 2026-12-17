<script lang="ts" setup>
/**
 * 授权节点树（角色/部门/岗位表单共用）
 *
 * 数据经对应 add/edit 接口的 getNodeList 分支获取（POST {type:'getNodeList', auth_id, ...}）。
 * 回显规则与旧后台 authorize-node-tree.js 一致：只按已保存的叶子节点 id 勾选，
 * 父节点由子节点派生勾选状态；后端若返回 checked 标记则优先采用。
 * 提交值包含全部勾选节点 + 半选父节点（与旧后台 layui 树提交口径一致）。
 * 树加载完成前禁止保存（readyKey 写入表单值镜像），避免网络延迟时误清空授权。
 */
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import { ElTree } from 'element-plus';

import { submitSystemAction } from '#/api/system';

interface NodeItem {
  checked?: boolean;
  children?: NodeItem[];
  id: number;
  title: string;
  [key: string]: any;
}

interface Props {
  /** 双向绑定的勾选节点 id 集合（vben form 注入） */
  modelValue?: number[];
  /** 编辑回显的已授权节点 id 集合（取自行数据或详情；列表行 auth 为标题串时为空数组） */
  authIds: number[];
  /** getNodeList 请求地址对应的动作（add/edit），与保存动作相同 */
  action: 'add' | 'edit';
  /** 附加参数（type=getNodeList 由组件固定携带；auth_id 由 authIds 生成；role/dept_id 可经 extraParams 传入） */
  extraParams?: Record<string, any>;
  /** 加载完成后写入 state 的就绪标记键名（保存前校验用） */
  readyKey?: string;
  /** 资源名（role/dept/post） */
  resource: string;
  /** 表单值镜像对象，配合 deptKey 联动（岗位按所选部门过滤节点树） */
  getState: () => Record<string, any>;
  /** 编辑岗位原部门，切换部门时不能回显原部门授权 */
  originalDeptId?: number;
  /** 需要联动监听的表单字段名（post 为 dept_id） */
  deptKey?: string;
  /** 树上方的警示文案（如无法回显授权时提示完整重选） */
  warnTip?: string;
}

const props = withDefaults(defineProps<Props>(), {
  deptKey: '',
  extraParams: () => ({}),
  // 勾选集合由 vben form 注入，无预置值
  modelValue: undefined,
  readyKey: '',
  originalDeptId: 0,
  warnTip: '',
});

const emit = defineEmits<{
  (e: 'update:modelValue', value: number[]): void;
  (e: 'loaded', ok: boolean): void;
}>();

const treeRef = ref();
const treeData = ref<NodeItem[]>([]);
const loading = ref(false);
let requestVersion = 0;
let hiddenAuthIds: number[] = [];

/** 递归收集叶子节点 id（回显只认叶子，父节点由 ElTree 依据子节点派生半选/全选） */
function collectLeafIds(nodes: NodeItem[], ids: Set<number>) {
  for (const node of nodes) {
    if (node.children?.length) {
      collectLeafIds(node.children, ids);
    } else {
      ids.add(node.id);
    }
  }
}

/** 递归收集后端已标记 checked 的节点 id */
function collectCheckedIds(nodes: NodeItem[], ids: number[]) {
  for (const node of nodes) {
    if (node.checked === true) {
      ids.push(node.id);
    }
    if (node.children?.length) {
      collectCheckedIds(node.children, ids);
    }
  }
}

/** 回显勾选：优先后端 checked 标记，否则按已保存授权的叶子 id 派生 */
async function restoreChecked(authIds: number[], version: number) {
  await nextTick();
  if (version !== requestVersion) return;
  const visibleIds = new Set<number>();
  const collectIds = (nodes: NodeItem[]) => {
    for (const node of nodes) {
      visibleIds.add(Number(node.id));
      if (node.children) collectIds(node.children);
    }
  };
  collectIds(treeData.value);
  // 已下线或不在当前树中的原授权不能因编辑其他字段被悄然清除。
  hiddenAuthIds = authIds.filter((id) => !visibleIds.has(id));
  const serverChecked: number[] = [];
  collectCheckedIds(treeData.value, serverChecked);
  const leafIds = new Set<number>();
  collectLeafIds(treeData.value, leafIds);
  treeRef.value?.setCheckedKeys(
    serverChecked.length ? serverChecked : authIds.filter((id) => leafIds.has(id)),
  );
  syncValue();
}

/** 把当前勾选（全选+半选，与旧后台提交口径一致）回写给表单 */
function syncValue() {
  const checked: number[] = treeRef.value?.getCheckedKeys(false) ?? [];
  const half: number[] = treeRef.value?.getHalfCheckedKeys() ?? [];
  emit('update:modelValue', [...new Set([...checked, ...half, ...hiddenAuthIds])]);
}

/** 加载节点树；完成（或失败）后写就绪标记，保存前据此拦截 */
async function loadTree() {
  const version = ++requestVersion;
  const state = props.getState();
  const deptId = props.deptKey ? Number(state[props.deptKey] ?? 0) : 0;
  const authIds = !props.deptKey || deptId === props.originalDeptId ? props.authIds : [];
  if (props.readyKey) state[props.readyKey] = false;
  loading.value = true;
  try {
    const params: Record<string, any> = {
      type: 'getNodeList',
      ...props.extraParams,
      auth_id: authIds.join(','),
    };
    if (props.deptKey) {
      params[props.deptKey] = deptId;
    }
    const list = await submitSystemAction<NodeItem[]>(
      props.resource,
      props.action,
      params,
    );
    if (version !== requestVersion) return;
    treeData.value = list ?? [];
    await restoreChecked(authIds, version);
    if (version !== requestVersion) return;
    if (props.readyKey) state[props.readyKey] = true;
    emit('loaded', true);
  } catch {
    // 请求失败或过期时不允许用未完成的树覆盖授权。
    if (version === requestVersion) emit('loaded', false);
  } finally {
    if (version === requestVersion) loading.value = false;
  }
}

/** 岗位场景：切换部门后按新部门重载节点树 */
watch(
  () => (props.deptKey ? props.getState()[props.deptKey] : undefined),
  (next, prev) => {
    if (props.deptKey && next !== prev) {
      loadTree();
    }
  },
);

function handleCheck() {
  syncValue();
}

onMounted(loadTree);
onBeforeUnmount(() => {
  requestVersion++;
});
</script>

<template>
  <div>
    <div v-if="warnTip" class="mb-2 text-xs text-warning">{{ warnTip }}</div>
    <div
      v-loading="loading"
      class="max-h-72 overflow-auto rounded-sm border border-solid border-border px-2 py-1"
    >
      <ElTree
        ref="treeRef"
        :data="treeData"
        :props="{ label: 'title', children: 'children' }"
        default-expand-all
        node-key="id"
        show-checkbox
        @check="handleCheck"
      />
    </div>
  </div>
</template>
