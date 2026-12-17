<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 系统管理通用页面实现（由 index.vue 按 route.meta.resource 注入资源名并以 :key 重挂载）
 *
 * 按 modules.ts 的模块配置渲染：搜索表单 + vxe 表格 + 工具栏/行操作 + 新增编辑抽屉。
 * 请求约定：POST /system.{resource}/{action}，列表参数 {page, limit, search}，
 * 业务错误由 request.ts 全局拦截器弹出，这里只吞掉 rejection 防止未处理告警。
 */
import type { UploadFile, UploadFiles } from 'element-plus';
import type { VxeGridListeners } from '#/adapter/vxe-table';

import { computed, reactive, ref, watch } from 'vue';
import { preferences } from '@vben/preferences';

import { Page, useVbenDrawer } from '@vben/common-ui';
import { IconifyIcon } from '@vben/icons';
import { resolveConfiguredIcon } from '#/utils/configured-icon';

import {
  ElAlert,
  ElButton,
  ElDialog,
  ElImage,
  ElMessage,
  ElMessageBox,
  ElSwitch,
  ElTag,
  ElUpload,
} from 'element-plus';

import { useVbenVxeGrid } from '#/adapter/vxe-table';
import {
  fetchSystemList,
  fetchDeptEditDetail,
  fetchUserEditDetail,
  submitSystemAction,
  uploadSystemFile,
} from '#/api/system';

import FormDrawerComp from './form-drawer.vue';
import LogDetailDrawerComp from './log-detail-drawer.vue';
import { type FormContext, hasNode, createModuleConfigs } from './modules';

const props = defineProps<{ resource: string }>();

/** 每种语言只生成一次配置，切换时保留页面和表单状态。 */
const translatedConfig = computed(() => {
  void preferences.app.locale;
  return createModuleConfigs()[props.resource];
});
let moduleConfig = translatedConfig.value;
/** 状态开关列的取值字段（节点管理为 is_auth，其余为 status） */
const statusField = moduleConfig?.statusField ?? 'status';

// ==================== 抽屉 ====================
const [FormDrawer, formDrawerApi] = useVbenDrawer({
  connectedComponent: FormDrawerComp,
});
const [LogDetail, logDetailApi] = useVbenDrawer({
  connectedComponent: LogDetailDrawerComp,
});

// ==================== 工具栏/行操作（按权限节点过滤） ====================
const visibleToolbarActions = computed(() => (translatedConfig.value?.toolbarActions?.filter((action) => hasNode(action.node)) ?? []));
const visibleRowActions = computed(() => (translatedConfig.value?.rowActions?.filter((action) => hasNode(action.node)) ?? []));
const canChangeStatus = hasNode(`${moduleConfig?.nodePrefix}/status`);

/** 行内排序快照（id -> 排序值），编辑收起时对比有变化才提交 */
const sortSnapshot = new Map<number, number>();
/** 上传状态在文件传输期间保持可见，防止重复选择并让慢速上传有反馈。 */
const uploading = ref(false);
const uploadDialogVisible = ref(false);
const uploadFiles = ref<UploadFiles>([]);

// ==================== 列表查询 ====================

/** 组装 search 参数：按模块搜索字段声明透传或转换（如时间区间转"起 - 止"） */
function buildSearchParams(formValues: Record<string, any>) {
  const search: Record<string, any> = {};
  for (const field of moduleConfig?.searchFields ?? []) {
    const value = formValues?.[field.field];
    if (value === undefined || value === null || value === '') {
      continue;
    }
    Object.assign(
      search,
      field.toParam ? field.toParam(value) : { [field.field]: value },
    );
  }
  return search;
}

/**
 * 行数据归一化：
 * - 菜单：兼容旧控制器 index 的 authorityId 映射字段与原生字段两种返回口径
 */
function normalizeRows(rows: any[]) {
  if (props.resource === 'menu') {
    return rows.map((row) => ({
      href: row.menuUrl ?? row.href,
      id: row.authorityId ?? row.id,
      icon: row.icon,
      isMenu: row.isMenu,
      pid: row.parentId ?? row.pid,
      remark: row.remark,
      sort: row.orderNumber ?? row.sort,
      status: row.status,
      target: row.target,
      title: row.authorityName ?? row.title,
    }));
  }
  return rows;
}

/** 表格查询代理（adapter 已配置 response 映射 items/total） */
async function query(
  { page, sorts }: { page: any; sorts: any[] },
  formValues: Record<string, any>,
) {
  const params: Record<string, any> = {
    limit: page.pageSize,
    page: page.currentPage,
    search: buildSearchParams(formValues ?? {}),
  };
  // 点击可排序列头时携带排序参数（后端 sortField 白名单校验）
  const firstSort = sorts?.find((item) => item.field && item.order);
  if (firstSort) {
    params.sortField = firstSort.field;
    params.sortType = firstSort.order;
  }
  const data = await fetchSystemList(props.resource, params);
  const rows = normalizeRows(data?.items ?? []);
  // 记录行内排序快照，用于判断哪些行被编辑过
  if (moduleConfig?.inlineSortField) {
    sortSnapshot.clear();
    for (const row of rows) {
      sortSnapshot.set(
        Number(row.id),
        Number(row[moduleConfig.inlineSortField] ?? 0),
      );
    }
  }
  return { items: rows, total: Number(data?.total ?? 0) };
}

// ==================== 表格 ====================
const [Grid, gridApi] = useVbenVxeGrid({
  formOptions:
    moduleConfig?.searchFields && moduleConfig.searchFields.length > 0
      ? {
          collapsed: false,
          schema: moduleConfig.searchFields.map((field) => ({
            component: field.component,
            componentProps: field.componentProps,
            defaultValue: field.defaultValue,
            fieldName: field.field,
            label: field.label,
          })),
          showCollapseButton: moduleConfig.searchFields.length > 3,
          submitButtonOptions: { content: $t('system.search2') },
        }
      : undefined,
  gridEvents: {
    // 行内排序（menu/notice/quick）：仅提交有变化的行，失败回滚显示值
    async editClosed({ column, row }) {
      const field = moduleConfig?.inlineSortField;
      if (!field || column.field !== field || !hasNode(`${moduleConfig?.nodePrefix}/sort`)) {
        return;
      }
      const value = Number(row[field] ?? 0);
      const original = sortSnapshot.get(Number(row.id));
      if (original === value) {
        return;
      }
      try {
        await submitSystemAction(props.resource, 'sort', {
          id: row.id,
          value,
        });
        sortSnapshot.set(Number(row.id), value);
        ElMessage.success($t('system.sortOrderSaved'));
      } catch {
        row[field] = original;
      }
    },
  } as VxeGridListeners,
  gridOptions: {
    columns: moduleConfig?.columns ?? [],
    editConfig: moduleConfig?.inlineSortField && hasNode(`${moduleConfig?.nodePrefix}/sort`)
      ? { mode: 'cell', trigger: 'click' }
      : undefined,
    id: `system-management-${props.resource}`,
    pagerConfig: moduleConfig?.pagination ? {} : { enabled: false },
    proxyConfig: {
      ajax: {
        query,
      },
    },
    rowConfig: { keyField: 'id' },
    // 使用可见行索引，使树节点展开或收起后仍按显示顺序连续编号。
    seqConfig: props.resource === 'node'
      ? { seqMethod: ({ _rowIndex }: { _rowIndex: number }) => _rowIndex + 1 }
      : undefined,
    // 节点表使用真实父子关系，不再依赖会被 HTML 折叠的空格缩进。
    treeConfig: props.resource === 'node'
      ? { parentField: 'parent_id', rowField: 'id', transform: true, expandAll: true, showLine: true }
      : undefined,
  },
});

/** 更新表头和搜索 schema，不重建表格或清空筛选值。 */
watch(() => preferences.app.locale, () => {
  moduleConfig = translatedConfig.value;
  gridApi.setGridOptions({ columns: moduleConfig?.columns ?? [] });
  if (moduleConfig?.searchFields) {
    gridApi.formApi.updateSchema(moduleConfig.searchFields.map((field) => ({
      fieldName: field.field, label: field.label, componentProps: field.componentProps,
    })) as never[]);
  }
  gridApi.formApi.setState({ submitButtonOptions: { content: $t('system.search2') } });
});

// ==================== 状态开关 ====================

/** 状态开关：成功后刷新列表；失败时行数据未变，开关自动回显原状态 */
async function changeStatus(row: Record<string, any>, value: boolean) {
  try {
    await submitSystemAction(props.resource, 'status', {
      id: row.id,
      status: value ? 1 : 0,
    });
    ElMessage.success($t('system.changesSaved'));
    gridApi.query();
  } catch {
    // 错误提示由全局拦截器弹出
  }
}

// ==================== 删除/清理/节点维护 ====================

/** 确认后删除（支持批量） */
async function delRows(rows: Record<string, any>[]) {
  const ids = rows.map((row) => row.id);
  try {
    await ElMessageBox.confirm(
      $t('system.deleteConfirm', { count: ids.length }),
      $t('system.confirmDeletion'),
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await submitSystemAction(props.resource, 'del', { id: ids });
    ElMessage.success($t('system.deletedSuccessfully'));
    gridApi.query();
  } catch {
    // 错误提示由全局拦截器弹出
  }
}

/** 按天数清理日志（7/30 天前，作用范围由后端按数据权限控制） */
async function cleanLog(days: number) {
  try {
    await ElMessageBox.confirm(
      $t('system.cleanConfirm', { days }),
      $t('system.confirmCleanup'),
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    const result = await submitSystemAction<{ deleted: number }>(props.resource, 'del', { time: days });
    ElMessage.success($t('system.cleanupCompleted', { count: result.deleted }));
    gridApi.query();
  } catch {
    // 错误提示由全局拦截器弹出
  }
}

/** 更新节点（force=1 强制更新：本地扫描结果覆盖数据库登记） */
async function refreshNode(force: number) {
  const tip =
    force === 1
      ? $t('system.forceRefreshOverwritesRegisteredNodesUsingTheLocal')
      : $t('system.refreshNodesControllerAnnotationsWillBeScannedAnd');
  try {
    await ElMessageBox.confirm(tip, $t('system.refreshNodes2'), { type: 'warning' });
  } catch {
    return;
  }
  try {
    // 动作大小写与旧控制器一致：refreshNode
    await submitSystemAction(props.resource, 'refreshNode', { force });
    ElMessage.success($t('system.nodesRefreshed'));
    gridApi.query();
  } catch {
    // 错误提示由全局拦截器弹出
  }
}

/** 清除失效节点 */
async function clearNodes() {
  try {
    await ElMessageBox.confirm(
      $t('system.removeInactiveNodes2'),
      $t('system.confirmRemoval'),
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    // 动作大小写与旧控制器一致：clearNode
    const result = await submitSystemAction<{ deleted: number }>(props.resource, 'clearNode');
    ElMessage.success(result.deleted ? $t('system.clearedNodes', { count: result.deleted }) : $t('system.noInactiveNodesCanBeSafelyRemovedReferenced'));
    gridApi.query();
  } catch {
    // 错误提示由全局拦截器弹出
  }
}

// ==================== 上传管理直传 ====================

/** 保留最新选择的文件，避免重复选择导致列表与实际提交对象不一致。 */
function handleUploadChange(file: UploadFile) {
  uploadFiles.value = [file];
}

/** 手动提交文件，失败时保留选择以便重试。 */
async function submitUpload() {
  const file = uploadFiles.value[0]?.raw;
  if (!file || uploading.value) {
    return;
  }
  uploading.value = true;
  try {
    await uploadSystemFile(file);
    ElMessage.success($t('system.uploadedSuccessfully'));
    uploadDialogVisible.value = false;
    uploadFiles.value = [];
    gridApi.query();
  } catch {
    // 业务和网络错误由全局拦截器提示，保留文件供重试。
  } finally {
    uploading.value = false;
  }
}

// ==================== 新增/编辑/详情 ====================

/** 打开新增/编辑抽屉（用户编辑先经 GET /system.user/edit 拉取回显详情） */
async function openForm(mode: 'add' | 'edit', row: null | Record<string, any> = null) {
  const formConfig = moduleConfig?.form;
  if (!formConfig) {
    return;
  }
  let detail: any;
  if (props.resource === 'user' && mode === 'edit' && row) {
    try {
      detail = await fetchUserEditDetail(Number(row.id));
    } catch {
      // 错误提示由全局拦截器弹出
      return;
    }
  }
  if (props.resource === 'dept' && mode === 'edit' && row) {
    try {
      detail = await fetchDeptEditDetail(Number(row.id));
    } catch {
      return;
    }
  }
  // 表单值镜像对象：schema 里的联动组件（岗位/节点树）与抽屉共用同一引用
  const state: Record<string, any> = reactive({});
  const ctx: FormContext = {
    detail,
    gridRows: gridApi.grid?.getTableData?.().fullData ?? [],
    mode,
    row,
    state,
  };
  const schema = formConfig.schema(ctx);
  const initialValues = formConfig.toFormValues(ctx);
  // 补齐 schema 声明的默认值（如新增的状态/数据权限）
  for (const item of schema) {
    if (
      item.fieldName &&
      item.defaultValue !== undefined &&
      initialValues[item.fieldName] === undefined
    ) {
      initialValues[item.fieldName] = item.defaultValue;
    }
  }
  const needNodeTree = schema.some(
    (item) => typeof item.component === 'object' && item.componentProps?.readyKey,
  );
  /** 管理员抽屉使用实体名称，避免将列表标题“管理员管理”拼入操作名称。 */
  const formTitle = () => props.resource === 'user'
    ? $t(mode === 'add' ? 'system.addUser' : 'system.editUser')
    : `${mode === 'add' ? $t('system.add') : $t('system.edit')} ${translatedConfig.value?.title ?? ''}`;
  formDrawerApi
    .setData({
      initialValues,
      onConfirm: async (values: Record<string, any>) => {
        const data = formConfig.toSubmit(values, ctx);
        await submitSystemAction(
          props.resource,
          mode === 'add' ? 'add' : 'edit',
          data,
        );
        ElMessage.success(mode === 'add' ? $t('system.addedSuccessfully') : $t('system.changesSaved'));
        gridApi.query();
      },
      readyKey: needNodeTree ? 'nodeTreeReady' : undefined,
      schema,
      getSchema: () => translatedConfig.value?.form?.schema(ctx) ?? [],
      getTitle: formTitle,
      state,
      title: formTitle(),
      validate: formConfig.validate
        ? (values: Record<string, any>) => formConfig.validate!(values, ctx)
        : undefined,
    })
    .open();
}

/** 行操作分发 */
function handleRowAction(
  action: { key: string },
  row: Record<string, any>,
): void {
  switch (action.key) {
    case 'addsub': {
      // 添加下级：预置上级后打开新增
      void openForm('add', { pid: row.id });
      break;
    }
    case 'del': {
      void delRows([row]);
      break;
    }
    case 'detail': {
      logDetailApi.setData(Number(row.id)).open();
      break;
    }
    case 'edit': {
      void openForm('edit', row);
      break;
    }
  }
}

/** 工具栏操作分发 */
function handleToolbarAction(action: { key: string }): void {
  switch (action.key) {
    case 'add': {
      void openForm('add');
      break;
    }
    case 'batchDel': {
      const rows: Record<string, any>[] =
        gridApi.grid?.getCheckboxRecords?.() ?? [];
      if (rows.length === 0) {
        ElMessage.warning($t('system.selectRecordsToDeleteFirst'));
        return;
      }
      void delRows(rows);
      break;
    }
    case 'cleanLog30': {
      void cleanLog(30);
      break;
    }
    case 'cleanLog7': {
      void cleanLog(7);
      break;
    }
    case 'clearNode': {
      void clearNodes();
      break;
    }
    case 'refreshNode': {
      void refreshNode(0);
      break;
    }
    case 'refreshNodeForce': {
      void refreshNode(1);
      break;
    }
  }
}

/** 上传记录缩略图仅图片类型显示（mime 由后端写入） */
function isImageMime(mime: unknown): boolean {
  return String(mime ?? '').startsWith('image/');
}

</script>

<template>
  <!-- 模块配置缺失（菜单 resource 拼写错误等）时给出可读提示而非空白页 -->
  <ElAlert
    v-if="!moduleConfig"
    :closable="false"
    class="m-4"
    :description="$t('system.missingResource', { resource: props.resource })"
    :title="$t('system.moduleConfigurationMissing')"
    type="warning"
  />
  <Page v-else :title="translatedConfig?.title">
    <Grid>
      <template #toolbar-tools>
        <template v-for="action in visibleToolbarActions" :key="action.key">
          <ElButton v-if="action.key === 'uploadFile'" native-type="button" class="mr-2" :type="action.type ?? 'primary'" @click="uploadDialogVisible = true">
            {{ action.label }}
          </ElButton>
          <ElButton v-else class="mr-2" :type="action.type ?? 'info'" @click="handleToolbarAction(action)">
            {{ action.label }}
          </ElButton>
        </template>
      </template>

      <!-- 新旧图标均使用本地资源，不存在的图标回退默认值。 -->
      <template #configured_icon="{ row }">
        <IconifyIcon :icon="resolveConfiguredIcon(row.icon)" class="mx-auto size-5" />
      </template>

      <!-- 用户头像（后端返回完整地址） -->
      <template #head_img="{ row }">
        <ElImage
          v-if="row.head_img"
          :preview-src-list="[row.head_img]"
          :src="row.head_img"
          class="h-10 w-10 rounded"
          fit="contain"
          preview-teleported
        />
        <span v-else>-</span>
      </template>

      <!-- 状态开关（字段按模块区分 status/is_auth） -->
      <template #status="{ row }">
        <ElSwitch
          :disabled="!canChangeStatus"
          :model-value="Number(row[statusField]) === 1"
          @change="(value: boolean | string | number) => changeStatus(row, Boolean(value))"
        />
      </template>


      <!-- 上传记录缩略图（full_url 由后端拼接） -->
      <template #thumb="{ row }">
        <ElImage
          v-if="isImageMime(row.mime) && row.full_url"
          :preview-src-list="[row.full_url]"
          :src="row.full_url"
          class="h-10 w-10"
          fit="contain"
          preview-teleported
        />
        <span v-else>{{ row.ext || $t('system.file') }}</span>
      </template>

      <!-- 日志路由（请求方式 + 地址） -->
      <template #route="{ row }">
        <ElTag v-if="row.route_type" class="mr-1" size="small" type="info">
          {{ row.route_type }}
        </ElTag>
        {{ row.route_url }}
      </template>

      <!-- 行操作 -->
      <template #actions="{ row }">
        <ElButton
          v-for="action in visibleRowActions"
          :key="action.key"
          link
          size="small"
          :type="action.type ?? 'primary'"
          @click="handleRowAction(action, row)"
        >
          {{ action.label }}
        </ElButton>
      </template>
    </Grid>

    <!-- 文件选择控件放在表格插槽外，按钮点击先同步显示弹窗。 -->
    <ElDialog
      v-model="uploadDialogVisible"
      append-to-body
      width="min(480px, 92vw)"
      :title="$t('system.uploadFile')"
      :close-on-click-modal="!uploading"
      :close-on-press-escape="!uploading"
      :show-close="!uploading"
      @closed="uploadFiles = []"
    >
      <ElUpload
        v-model:file-list="uploadFiles"
        action="#"
        :auto-upload="false"
        :disabled="uploading"
        :on-change="handleUploadChange"
      >
        <ElButton native-type="button" :disabled="uploading">{{ $t('system.chooseUploadFile') }}</ElButton>
      </ElUpload>
      <template #footer>
        <ElButton native-type="button" :disabled="uploading" @click="uploadDialogVisible = false">{{ $t('system.cancelUpload') }}</ElButton>
        <ElButton native-type="button" type="primary" :loading="uploading" :disabled="uploadFiles.length === 0" @click="submitUpload">{{ $t('system.upload') }}</ElButton>
      </template>
    </ElDialog>

    <!-- 新增/编辑抽屉与日志详情抽屉 -->
    <FormDrawer />
    <LogDetail />
  </Page>
</template>
