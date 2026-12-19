import { $t } from '#/locales';

/**
 * 系统管理各模块配置（列表/搜索/表单/操作按模块声明，由 index.vue 统一渲染）
 *
 * 说明：
 * - 权限节点沿用旧后台命名（system.user/add 等），经 hasNode 与 accessCodes 比较
 *   （规则与后端 RoleService::auth 一致：小写 + 去下划线）
 * - 表单 schema 兼容 vben 表单组件名与本项目自定义组件（OptionSelect/NodeTree/
 *   UploadField），字段与旧控制器 add/edit 的入参一一对应
 * - index.vue 负责：请求发送、弹窗驱动、行内操作；本文件只做"是什么"的声明
 */
import { markRaw } from 'vue';

import { useAccessStore } from '@vben/stores';

import { ElMessageBox } from 'element-plus';

import IconField from './icon-field.vue';
import NodeTree from './node-tree.vue';
import OptionSelect from './option-select.vue';
import UploadField from './upload-field.vue';

/** 表单 schema 项（兼容字符串组件名与自定义组件对象，类型从宽并加注释说明） */
export type SchemaItem = Record<string, any>;

/** 打开表单抽屉时的上下文：模式、行数据、用户编辑详情、当前表格数据、表单值镜像 */
export interface FormContext {
  detail?: any;
  gridRows: any[];
  mode: 'add' | 'edit';
  row: null | Record<string, any>;
  state: Record<string, any>;
}

/** 搜索字段配置 */
export interface SearchFieldConfig {
  component: any;
  componentProps?: Record<string, any>;
  defaultValue?: any;
  field: string;
  label: string;
  /** 组装 search 参数（如时间区间转"起 - 止"字符串）；缺省时原值透传 */
  toParam?: (value: any) => Record<string, any>;
}

/** 表格列配置（slot 为 index.vue 中的具名插槽） */
export interface ColumnConfig {
  editRender?: Record<string, any>;
  field?: string;
  fixed?: 'left' | 'right';
  formatter?: (params: { cellValue: any; row: any }) => string;
  minWidth?: number;
  showOverflow?: boolean;
  slots?: { default: string };
  sortable?: boolean;
  treeNode?: boolean;
  title: string;
  type?: 'checkbox' | 'seq';
  width?: number;
}

/** 行操作配置 */
export interface RowActionConfig {
  key: 'addsub' | 'del' | 'detail' | 'edit';
  label: string;
  /** 权限节点（空串表示不校验权限，如打开下载链接） */
  node: string;
  type?: 'danger' | 'primary' | 'warning';
}

/** 工具栏操作配置 */
export interface ToolbarActionConfig {
  key:
    | 'add'
    | 'batchDel'
    | 'cleanLog7'
    | 'cleanLog30'
    | 'clearNode'
    | 'refreshNode'
    | 'refreshNodeForce'
    | 'uploadFile';
  label: string;
  node: string;
  type?: 'danger' | 'primary' | 'warning';
}

/** 模块表单配置 */
export interface ModuleFormConfig {
  /** 跨字段校验（返回 true 通过，返回文案则提示并阻止提交；可异步做二次确认） */
  validate?: (
    values: Record<string, any>,
    ctx: FormContext,
  ) => Promise<string | true> | string | true;
  /** 表单值转提交参数（与旧控制器 add/edit 入参一一对应） */
  toSubmit: (
    values: Record<string, any>,
    ctx: FormContext,
  ) => Record<string, any>;
  /** 行数据/详情转表单回显值 */
  toFormValues: (ctx: FormContext) => Record<string, any>;
  /** 构建 schema（编辑时可依据行数据生成回显联动配置） */
  schema: (ctx: FormContext) => SchemaItem[];
}

/** 模块配置 */
export interface ModuleConfig {
  /** 权限节点前缀（如 system.user） */
  nodePrefix: string;
  /** 是否分页（后端全量返回的树形/全量列表为 false） */
  pagination: boolean;
  resource: string;
  rowActions?: RowActionConfig[];
  /** 状态列取值字段（默认 status；节点管理为 is_auth） */
  statusField?: string;
  title: string;
  /** 行内排序（menu/notice/quick 的排序即时保存） */
  inlineSortField?: string;
  toolbarActions?: ToolbarActionConfig[];
  form?: ModuleFormConfig;
  searchFields?: SearchFieldConfig[];
  columns: ColumnConfig[];
}

// ==================== 自定义表单组件（markRaw 防止被响应式代理告警） ====================
const IconFieldComp = markRaw(IconField);
const OptionSelectComp = markRaw(OptionSelect);
const NodeTreeComp = markRaw(NodeTree);
const UploadFieldComp = markRaw(UploadField);

/**
 * 权限节点判断：与 accessCodes 逐个比较（两侧都做小写+去下划线归一化，
 * 与后端 RoleService::auth 的比较规则一致；超管登录时后端同样返回登记节点）
 */
export function hasNode(node: string): boolean {
  if (!node) {
    return true;
  }
  const codes = useAccessStore().accessCodes ?? [];
  const normalize = (value: string) => value.toLowerCase().replaceAll('_', '');
  const target = normalize(node);
  return codes.some((code) => normalize(String(code)) === target);
}

/** 每次切换语言时重新生成配置，避免模块加载时固化翻译。 */
export function createModuleConfigs(): Record<string, ModuleConfig> {
  // ==================== 通用常量 ====================
  /** 启用/禁用选项（与旧后台状态开关一致：1 开启，0 禁用） */
  const STATUS_OPTIONS = [
    { label: $t('system.enabled'), value: 1 },
    { label: $t('system.disabled'), value: 0 },
  ];

  /** 存储方式选项（与旧后台上传设置一致） */
  const UPLOAD_TYPE_OPTIONS = [
    { label: $t('system.local'), value: 0 },
    { label: $t('system.qiniuCloud'), value: 1 },
    { label: $t('system.tencentCloud'), value: 2 },
    { label: $t('system.alibabaCloud'), value: 3 },
  ];

  /** 上传记录使用状态（0 未使用：超期由定时任务清理） */
  const UPLOAD_STATUS_OPTIONS = [
    { label: $t('system.unused'), value: 0 },
    { label: $t('system.inUse'), value: 1 },
  ];

  /** 创建时间区间搜索字段（后端按 "起 - 止" explode 解析） */
  const TIME_SEARCH_FIELD: SearchFieldConfig = {
    component: 'DatePicker',
    componentProps: {
      endPlaceholder: $t('system.endTime'),
      startPlaceholder: $t('system.startTime'),
      type: 'datetimerange',
      valueFormat: 'YYYY-MM-DD HH:mm:ss',
    },
    field: 'time',
    label: $t('system.createdAt'),
    toParam: (value) =>
      Array.isArray(value) && value[0] && value[1]
        ? { time: `${value[0]} - ${value[1]}` }
        : {},
  };

  /** 状态搜索字段 */
  const STATUS_SEARCH_FIELD: SearchFieldConfig = {
    component: 'Select',
    componentProps: { options: STATUS_OPTIONS, placeholder: $t('system.status') },
    field: 'status',
    label: $t('system.status'),
  };

  /** 文本搜索字段快捷工厂 */
  function textSearch(field: string, label: string, placeholder?: string): SearchFieldConfig {
    return {
      component: 'Input',
      componentProps: { placeholder: placeholder ?? label },
      field,
      label,
    };
  }

  /**
   * 解析行数据里的授权节点 id 串（如 "1,2,3"）
   * 角色列表的 auth 为节点标题串（旧控制器展示口径），无法解析时返回空数组，
   * 由 warnAuthTip 提示重新勾选，避免误清空授权
   */
  function parseAuthIds(raw: any): number[] {
    const str = String(raw ?? '').trim();
    if (!/^\d+(,\d+)*$/.test(str)) {
      return [];
    }
    return str.split(',').map((id) => Number(id));
  }

  /** 菜单上级选项：由当前列表数据生成（带层级缩进，与旧后台 getPidMenuList 口径一致） */
  function buildMenuPidOptions(rows: any[]): { label: string; value: number }[] {
    const byId = new Map(rows.map((row) => [row.id, row]));
    const depth = (row: any): number => {
      let current = row;
      let level = 0;
      while (current?.pid && byId.has(current.pid) && level < 10) {
        current = byId.get(current.pid);
        level++;
      }
      return level;
    };
    return rows.map((row) => {
      const level = depth(row);
      return {
        label: `${'　'.repeat(level)}${level > 0 ? '├ ' : ''}${row.title}`,
        value: row.id,
      };
    });
  }

  /** 按各模块最长的一组操作分配宽度，横向滚动时仍能看到行操作。 */
  function actionColumn(width: number): ColumnConfig {
    return { fixed: 'right', slots: { default: 'actions' }, title: $t('system.actions'), width };
  }

  // ==================== 各模块配置 ====================

  /** 管理员管理（沿用 system.user 权限节点和接口） */
  const userModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', sortable: true, title: 'ID', width: 70 },
      // 图片需要撑开行高，不能使用全局固定高度的溢出省略。
      { minWidth: 70, showOverflow: false, slots: { default: 'head_img' }, title: $t('system.avatar'), width: 80 },
      { field: 'username', minWidth: 120, title: $t('system.username') },
      { field: 'phone', minWidth: 120, title: $t('system.phoneNumber') },
      { field: 'email', minWidth: 160, title: $t('system.email') },
      { field: 'role', minWidth: 100, title: $t('system.role') },
      { field: 'create_time', sortable: true, title: $t('system.createdAt'), width: 160 },
      { field: 'login_time', sortable: true, title: $t('system.lastLogin'), width: 160 },
      { field: 'status', slots: { default: 'status' }, sortable: true, title: $t('system.status'), width: 90 },
      { field: 'remarks', minWidth: 120, title: $t('system.remarks') },
      actionColumn(110),
    ],
    form: {
      schema: (ctx) => {
        const isEdit = ctx.mode === 'edit';
        const items: SchemaItem[] = [
          {
            component: UploadFieldComp,
            componentProps: { folder: 'avatar', tip: $t('system.recommendedSize64x64LeaveBlankToUseThe') },
            fieldName: 'head_img',
            label: $t('system.avatar'),
          },
          {
            component: 'Input',
            fieldName: 'username',
            label: $t('system.username'),
            rules: 'required',
          },
          { component: 'Input', fieldName: 'phone', label: $t('system.phoneNumber') },
          { component: 'Input', fieldName: 'email', label: $t('system.email') },
          {
            component: 'Input',
            componentProps: {
              placeholder: isEdit ? $t('system.leaveBlankToKeepTheCurrentPassword') : $t('system.enterALoginPassword'),
              type: 'password',
            },
            fieldName: 'password',
            label: $t('system.password'),
            rules: isEdit ? undefined : 'required',
          },
          {
            component: 'Input',
            componentProps: {
              placeholder: isEdit ? $t('system.reEnterTheNewPassword') : $t('system.enterThePasswordAgain'),
              type: 'password',
            },
            fieldName: 'repassword',
            label: $t('system.confirmPassword'),
            rules: isEdit ? undefined : 'required',
          },
          {
            component: 'RadioGroup',
            componentProps: { options: STATUS_OPTIONS },
            defaultValue: 1,
            fieldName: 'status',
            label: $t('system.status'),
          },
          {
            component: OptionSelectComp,
            // 授权来源只暴露角色：部门/岗位模式账号改资料时由后端沿用原值，避免前端省字段清空部门授权
            componentProps: { placeholder: $t('system.pleaseSelect'), type: 'role' },
            fieldName: 'role',
            label: $t('system.role'),
            rules: 'required',
          },
          {
            component: 'Input',
            componentProps: { rows: 2, type: 'textarea' },
            fieldName: 'remarks',
            label: $t('system.remarks'),
          },
        ];
        return items;
      },
      toFormValues: (ctx) => {
        if (ctx.mode === 'add') {
          return { status: 1 };
        }
        const admin = ctx.detail?.admin ?? {};
        return {
          email: admin.email ?? '',
          head_img: admin.head_img ?? '',
          password: '',
          phone: admin.phone ?? '',
          remarks: admin.remarks ?? '',
          repassword: '',
          role: admin.role || undefined,
          status: Number(admin.status ?? 1),
          username: admin.username ?? '',
        };
      },
      toSubmit: (values, ctx) => {
        const data: Record<string, any> = {
          email: values.email ?? '',
          head_img: values.head_img ?? '',
          phone: values.phone ?? '',
          remarks: values.remarks ?? '',
          role: Number(values.role ?? 0),
          status: Number(values.status ?? 1),
          username: values.username ?? '',
        };
        if (ctx.mode === 'edit') {
          data.id = ctx.row?.id;
        }
        if (ctx.mode === 'add' || values.password) {
          // 新增必传密码；编辑仅在填写了新密码才提交（留空表示不修改）
          data.password = values.password ?? '';
          data.repassword = values.repassword ?? '';
        }
        return data;
      },
      validate: (values, ctx) => {
        if (ctx.mode === 'add' && !values.password) {
          return $t('system.enterALoginPassword');
        }
        if (values.password && values.password !== values.repassword) {
          return $t('system.thePasswordsDoNotMatch');
        }
        // 新增只走角色授权；部门/岗位/data_scope/pid 由服务端按既有策略兜底
        if (ctx.mode === 'add' && !values.role) {
          return $t('system.pleaseSelect');
        }
        return true;
      },
    },
    nodePrefix: 'system.user',
    pagination: true,
    resource: 'user',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.user/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.user/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('username', $t('system.username')),
      textSearch('phone', $t('system.phoneNumber')),
      textSearch('email', $t('system.email')),
      {
        component: OptionSelectComp,
        componentProps: { placeholder: $t('system.filterByRole'), type: 'role' },
        field: 'role',
        label: $t('system.role'),
      },
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.users'),
    toolbarActions: [
      { key: 'add', label: $t('system.addUser'), node: 'system.user/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.user/del', type: 'danger' },
    ],
  };

  /** 角色管理 */
  const roleModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', sortable: true, title: 'ID', width: 70 },
      { field: 'name', minWidth: 140, title: $t('system.roleName') },
      { field: 'auth', minWidth: 240, title: $t('system.permissionNodes') },
      { field: 'status', slots: { default: 'status' }, sortable: true, title: $t('system.status'), width: 90 },
      { field: 'create_time', sortable: true, title: $t('system.createdAt'), width: 160 },
      actionColumn(110),
    ],
    form: {
      schema: (ctx) => {
        const authIds = parseAuthIds(ctx.row?.auth_id ?? ctx.row?.auth);
        return [
          {
            component: 'Input',
            fieldName: 'name',
            label: $t('system.roleName'),
            rules: 'required',
          },
          {
            component: NodeTreeComp,
            componentProps: {
              action: ctx.mode,
              authIds,
              readyKey: 'nodeTreeReady',
              resource: 'role',
              // state 供组件加载完成后写就绪标记（保存前校验拦截误清空授权）
              getState: () => ctx.state,
              // 角色列表的 auth 为节点标题串时无法回显，提示完整重选防止误清空授权
              warnTip:
                authIds.length === 0 && String(ctx.row?.auth_id ?? ctx.row?.auth ?? '').trim()
                  ? $t('system.theReturnedPermissionsContainNodeNamesAndCannot')
                  : '',
            },
            fieldName: 'node',
            label: $t('system.assignNodes'),
          },
          {
            component: 'RadioGroup',
            componentProps: { options: STATUS_OPTIONS },
            defaultValue: 1,
            fieldName: 'status',
            label: $t('system.status'),
          },
        ];
      },
      toFormValues: (ctx) => ({
        name: ctx.row?.name ?? '',
        node: parseAuthIds(ctx.row?.auth_id ?? ctx.row?.auth),
        status: Number(ctx.row?.status ?? 1),
      }),
      toSubmit: (values, ctx) => ({
        id: ctx.row?.id,
        name: values.name ?? '',
        node: Array.isArray(values.node) ? values.node : [],
        status: Number(values.status ?? 1),
      }),
      validate: async (values, ctx) => {
        // 编辑保护：列表行的 auth 为节点标题串时无法回显勾选，
        // 保存会以当前勾选覆盖原授权，必须显式确认（取消则中断保存）
        if (
          ctx.mode === 'edit' &&
          parseAuthIds(ctx.row?.auth_id ?? ctx.row?.auth).length === 0 &&
          String(ctx.row?.auth_id ?? ctx.row?.auth ?? '').trim()
        ) {
          try {
            await ElMessageBox.confirm(
              $t('system.authConfirm', { count: Array.isArray(values.node) ? values.node.length : 0 }),
              $t('system.confirmPermissionReplacement'),
              { type: 'warning' },
            );
          } catch {
            return $t('system.saveCancelledPermissionsWereNotChanged');
          }
        }
        return true;
      },
    },
    nodePrefix: 'system.role',
    pagination: true,
    resource: 'role',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.role/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.role/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('role', $t('system.roleID'), $t('system.searchByRoleID')),
      STATUS_SEARCH_FIELD,
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.roles'),
    toolbarActions: [
      { key: 'add', label: $t('system.addRole'), node: 'system.role/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.role/del', type: 'danger' },
    ],
  };

  /** 部门管理（树形全量列表，不分页） */
  const deptModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'name', minWidth: 200, title: $t('system.departmentName') },
      { field: 'sort', title: $t('system.sortOrder'), width: 80 },
      { field: 'remarks', minWidth: 140, title: $t('system.remarks') },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      { field: 'create_time', title: $t('system.createdAt'), width: 160 },
      actionColumn(110),
    ],
    form: {
      schema: (ctx) => {
        const authIds = parseAuthIds(ctx.detail?.row?.auth ?? ctx.row?.auth_id ?? ctx.row?.auth);
        return [
          {
            component: OptionSelectComp,
            componentProps: {
              optionParams: { exclude_id: ctx.row?.id ?? 0, pid_mode: 1 },
              placeholder: $t('system.leaveBlankForATopLevelDepartment'),
              type: 'dept',
            },
            fieldName: 'pid',
            label: $t('system.parentDepartment'),
          },
          {
            component: 'Input',
            fieldName: 'name',
            label: $t('system.departmentName'),
            rules: 'required',
          },
          {
            component: 'InputNumber',
            defaultValue: 0,
            fieldName: 'sort',
            label: $t('system.sortOrder'),
          },
          {
            component: 'RadioGroup',
            componentProps: { options: STATUS_OPTIONS },
            defaultValue: 1,
            fieldName: 'status',
            label: $t('system.status'),
          },
          {
            component: 'Input',
            componentProps: { rows: 2, type: 'textarea' },
            fieldName: 'remarks',
            label: $t('system.remarks'),
          },
          {
            component: NodeTreeComp,
            componentProps: {
              action: ctx.mode,
              authIds,
              readyKey: 'nodeTreeReady',
              resource: 'dept',
              // state 供组件加载完成后写就绪标记（保存前校验拦截误清空授权）
              getState: () => ctx.state,
              warnTip:
                authIds.length === 0 && String(ctx.detail?.row?.auth ?? ctx.row?.auth_id ?? ctx.row?.auth ?? '').trim()
                  ? $t('system.theDepartmentNodeIDsCannotBeParsedSelect')
                  : '',
            },
            fieldName: 'node',
            label: $t('system.authorizedNodes'),
          },
        ];
      },
      toFormValues: (ctx) => ({
        // 部门列表树序会把缩进前缀拼进name（SystemDept::getTreeDeptList），编辑必须取edit详情里的原始名称，
        // 否则保存会把"　├ 前缀"写进部门名且每次保存逐次累积
        name: ctx.detail?.row?.name ?? ctx.row?.name ?? '',
        node: parseAuthIds(ctx.detail?.row?.auth ?? ctx.row?.auth_id ?? ctx.row?.auth),
        pid: ctx.row?.pid || undefined,
        remarks: ctx.row?.remarks ?? '',
        sort: Number(ctx.row?.sort ?? 0),
        status: Number(ctx.row?.status ?? 1),
      }),
      toSubmit: (values, ctx) => ({
        id: ctx.row?.id,
        name: values.name ?? '',
        node: Array.isArray(values.node) ? values.node : [],
        pid: Number(values.pid ?? 0),
        remarks: values.remarks ?? '',
        sort: Number(values.sort ?? 0),
        status: Number(values.status ?? 1),
      }),
    },
    nodePrefix: 'system.dept',
    pagination: false,
    resource: 'dept',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.dept/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.dept/del', type: 'danger' },
    ],
    searchFields: [textSearch('name', $t('system.departmentName')), STATUS_SEARCH_FIELD],
    title: $t('system.departments'),
    toolbarActions: [
      { key: 'add', label: $t('system.addDepartment'), node: 'system.dept/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.dept/del', type: 'danger' },
    ],
  };

  /** 岗位管理（全量列表，不分页；节点树按所选部门过滤） */
  const postModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'dept_name', minWidth: 140, title: $t('system.department') },
      { field: 'name', minWidth: 160, title: $t('system.positionName') },
      { field: 'sort', title: $t('system.sortOrder'), width: 80 },
      { field: 'remarks', minWidth: 140, title: $t('system.remarks') },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      { field: 'create_time', title: $t('system.createdAt'), width: 160 },
      actionColumn(110),
    ],
    form: {
      schema: (ctx) => {
        const authIds = parseAuthIds(ctx.row?.auth_id ?? ctx.row?.auth);
        return [
          {
            component: OptionSelectComp,
            componentProps: { placeholder: $t('system.selectADepartment'), type: 'dept' },
            fieldName: 'dept_id',
            label: $t('system.department'),
            rules: 'selectRequired',
          },
          {
            component: 'Input',
            fieldName: 'name',
            label: $t('system.positionName'),
            rules: 'required',
          },
          {
            component: 'InputNumber',
            defaultValue: 0,
            fieldName: 'sort',
            label: $t('system.sortOrder'),
          },
          {
            component: 'RadioGroup',
            componentProps: { options: STATUS_OPTIONS },
            defaultValue: 1,
            fieldName: 'status',
            label: $t('system.status'),
          },
          {
            component: 'Input',
            componentProps: { rows: 2, type: 'textarea' },
            fieldName: 'remarks',
            label: $t('system.remarks'),
          },
          {
            component: NodeTreeComp,
            componentProps: {
              action: ctx.mode,
              authIds,
              deptKey: 'dept_id',
              readyKey: 'nodeTreeReady',
              getState: () => ctx.state,
              originalDeptId: Number(ctx.row?.dept_id ?? 0),
              resource: 'post',
              warnTip: $t('system.onlyNodesAuthorizedForTheSelectedDepartmentAre'),
            },
            fieldName: 'node',
            label: $t('system.assignNodes'),
          },
        ];
      },
      toFormValues: (ctx) => ({
        dept_id: ctx.row?.dept_id || undefined,
        name: ctx.row?.name ?? '',
        node: parseAuthIds(ctx.row?.auth_id ?? ctx.row?.auth),
        remarks: ctx.row?.remarks ?? '',
        sort: Number(ctx.row?.sort ?? 0),
        status: Number(ctx.row?.status ?? 1),
      }),
      toSubmit: (values, ctx) => ({
        dept_id: Number(values.dept_id ?? 0),
        id: ctx.row?.id,
        name: values.name ?? '',
        node: Array.isArray(values.node) ? values.node : [],
        remarks: values.remarks ?? '',
        sort: Number(values.sort ?? 0),
        status: Number(values.status ?? 1),
      }),
    },
    nodePrefix: 'system.post',
    pagination: false,
    resource: 'post',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.post/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.post/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('name', $t('system.positionName')),
      {
        component: OptionSelectComp,
        componentProps: { placeholder: $t('system.filterByDepartment'), type: 'dept' },
        field: 'dept_id',
        label: $t('system.department2'),
      },
      STATUS_SEARCH_FIELD,
    ],
    title: $t('system.positions'),
    toolbarActions: [
      { key: 'add', label: $t('system.addPosition'), node: 'system.post/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.post/del', type: 'danger' },
    ],
  };

  /** 菜单管理（全量列表，排序行内保存；列表字段兼容旧控制器 authorityId 映射口径） */
  const menuModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'title', minWidth: 160, title: $t('system.permissionName') },
      { field: 'icon', slots: { default: 'configured_icon' }, title: $t('system.icon'), width: 75 },
      { field: 'href', minWidth: 180, title: $t('system.menuURL') },
      {
        field: 'isMenu',
        formatter: ({ cellValue }) => (Number(cellValue) === 0 ? $t('system.topLevelMenu') : $t('system.submenu')),
        title: $t('system.type'),
        width: 90,
      },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      {
        editRender: { name: 'input' },
        field: 'sort',
        title: $t('system.sortOrder'),
        width: 130,
      },
      { field: 'remark', minWidth: 120, title: $t('system.remarks') },
      actionColumn(155),
    ],
    form: {
      schema: (ctx) => [
        {
          component: 'Select',
          componentProps: {
            options: buildMenuPidOptions(ctx.gridRows),
            placeholder: $t('system.leaveBlankForATopLevelMenu'),
          },
          fieldName: 'pid',
          label: $t('system.parentMenu'),
        },
        {
          component: 'Input',
          fieldName: 'title',
          label: $t('system.menuName'),
          rules: 'required',
        },
        { component: IconFieldComp, componentProps: { menuId: ctx.mode === 'edit' ? Number(ctx.row?.id) : undefined }, fieldName: 'icon', label: $t('system.icon') },
        { component: 'Input', fieldName: 'href', label: $t('system.menuURL') },
        {
          component: 'Select',
          componentProps: {
            options: [
              { label: $t('system.currentWindow'), value: '_self' },
              { label: $t('system.newWindow'), value: '_blank' },
            ],
            placeholder: $t('system.howToOpenTheLink'),
          },
          defaultValue: '_self',
          fieldName: 'target',
          label: $t('system.openIn'),
        },
        {
          component: 'InputNumber',
          defaultValue: 0,
          fieldName: 'sort',
          label: $t('system.sortOrder'),
        },
        { component: 'Input', fieldName: 'remark', label: $t('system.remarks') },
      ],
      toFormValues: (ctx) => ({
        href: ctx.row?.href ?? '',
        icon: ctx.row?.icon,
        pid: ctx.row?.pid || undefined,
        remark: ctx.row?.remark ?? '',
        sort: Number(ctx.row?.sort ?? 0),
        target: ctx.row?.target ?? '_self',
        title: ctx.row?.title ?? '',
      }),
      toSubmit: (values, ctx) => {
        const data: Record<string, any> = {
          href: values.href ?? '',
          ...(values.icon !== undefined ? { icon: values.icon ?? '' } : {}),
          pid: Number(values.pid ?? 0),
          remark: values.remark ?? '',
          sort: Number(values.sort ?? 0),
          target: values.target ?? '_self',
          title: values.title ?? '',
        };
        if (ctx.mode === 'edit') {
          data.id = ctx.row?.id;
        }
        return data;
      },
    },
    nodePrefix: 'system.menu',
    inlineSortField: 'sort',
    pagination: false,
    resource: 'menu',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.menu/edit' },
      { key: 'addsub', label: $t('system.addChild'), node: 'system.menu/addsub' },
      { key: 'del', label: $t('system.delete'), node: 'system.menu/del', type: 'danger' },
    ],
    title: $t('system.menus'),
    toolbarActions: [
      { key: 'add', label: $t('system.addMenu'), node: 'system.menu/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.menu/del', type: 'danger' },
    ],
  };

  /** 节点管理（全量树列表；状态写入 is_auth） */
  const nodeModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 60 },
      { field: 'node', minWidth: 260, title: $t('system.systemNode'), treeNode: true },
      { field: 'title', minWidth: 160, title: $t('system.nodeName') },
      { field: 'create_time', title: $t('system.createdAt'), width: 170 },
      { field: 'is_auth', slots: { default: 'status' }, title: $t('system.status'), width: 100 },
    ],
    nodePrefix: 'system.node',
    pagination: false,
    resource: 'node',
    statusField: 'is_auth',
    title: $t('system.nodes'),
    toolbarActions: [
      {
        key: 'refreshNode',
        label: $t('system.refreshNodes'),
        node: 'system.node/refreshNode',
        type: 'primary',
      },
      {
        key: 'refreshNodeForce',
        label: $t('system.forceRefresh'),
        node: 'system.node/refreshNode',
        type: 'warning',
      },
      {
        key: 'clearNode',
        label: $t('system.removeInactiveNodes'),
        node: 'system.node/clearNode',
        type: 'danger',
      },
    ],
  };

  /** 日志管理（详情经 log/detail；支持按时间批量清理） */
  const logModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', sortable: true, title: 'ID', width: 70 },
      { field: 'username', title: $t('system.user'), width: 100 },
      { field: 'title', minWidth: 140, title: $t('system.requestTitle') },
      { field: 'ip', minWidth: 150, title: $t('system.ipAddress') },
      { field: 'route_url', minWidth: 200, slots: { default: 'route' }, title: $t('system.route') },
      { field: 'create_time', sortable: true, title: $t('system.createdAt'), width: 170 },
      actionColumn(110),
    ],
    nodePrefix: 'system.log',
    pagination: true,
    resource: 'log',
    rowActions: [
      { key: 'detail', label: $t('system.details'), node: 'system.log/detail' },
      { key: 'del', label: $t('system.delete'), node: 'system.log/del', type: 'danger' },
    ],
    searchFields: [
      {
        component: OptionSelectComp,
        componentProps: { placeholder: $t('system.filterByUser'), type: 'admin' },
        field: 'uid',
        label: $t('system.user'),
      },
      textSearch('content', $t('system.content')),
      textSearch('ip', $t('system.ipAddress')),
      textSearch('title', $t('system.requestTitle')),
      textSearch('route_url', $t('system.route')),
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.logs'),
    toolbarActions: [
      {
        key: 'cleanLog7',
        label: $t('system.clearLogsOlderThan7Days'),
        node: 'system.log/del',
        type: 'warning',
      },
      {
        key: 'cleanLog30',
        label: $t('system.clearLogsOlderThan30Days'),
        node: 'system.log/del',
        type: 'warning',
      },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.log/del', type: 'danger' },
    ],
  };

  /** 系统公告（排序行内保存） */
  const noticeModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'title', minWidth: 140, title: $t('system.title') },
      { field: 'content', minWidth: 200, title: $t('system.content') },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      {
        editRender: { name: 'input' },
        field: 'sort',
        title: $t('system.sortOrder'),
        width: 130,
      },
      { field: 'create_time', sortable: true, title: $t('system.createdAt'), width: 160 },
      actionColumn(110),
    ],
    form: {
      schema: () => [
        {
          component: 'Input',
          fieldName: 'title',
          label: $t('system.title'),
          rules: 'required',
        },
        {
          component: 'Input',
          componentProps: { rows: 6, type: 'textarea' },
          fieldName: 'content',
          label: $t('system.content'),
          rules: 'required',
        },
        {
          component: 'RadioGroup',
          componentProps: { options: STATUS_OPTIONS },
          defaultValue: 1,
          fieldName: 'status',
          label: $t('system.status'),
        },
        {
          component: 'InputNumber',
          defaultValue: 0,
          fieldName: 'sort',
          label: $t('system.sortOrder'),
        },
      ],
      toFormValues: (ctx) => ({
        content: ctx.row?.content ?? '',
        sort: Number(ctx.row?.sort ?? 0),
        status: Number(ctx.row?.status ?? 1),
        title: ctx.row?.title ?? '',
      }),
      toSubmit: (values, ctx) => ({
        content: values.content ?? '',
        id: ctx.row?.id,
        sort: Number(values.sort ?? 0),
        status: Number(values.status ?? 1),
        title: values.title ?? '',
      }),
    },
    nodePrefix: 'system.notice',
    inlineSortField: 'sort',
    pagination: true,
    resource: 'notice',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.notice/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.notice/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('title', $t('system.title')),
      textSearch('content', $t('system.content')),
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.announcements'),
    toolbarActions: [
      { key: 'add', label: $t('system.addAnnouncement'), node: 'system.notice/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.notice/del', type: 'danger' },
    ],
  };

  /** IP白名单 */
  const ipModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'ip', minWidth: 140, title: $t('system.ipAddress') },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      { field: 'remarks', minWidth: 160, title: $t('system.remarks') },
      { field: 'create_time', sortable: true, title: $t('system.createdAt'), width: 160 },
      actionColumn(110),
    ],
    form: {
      schema: () => [
        {
          component: 'Input',
          componentProps: {
            placeholder: $t('system.supportsAnIPWildcardOrCIDREG'),
          },
          fieldName: 'ip',
          label: $t('system.ipRule'),
          rules: 'required',
        },
        {
          component: 'RadioGroup',
          componentProps: { options: STATUS_OPTIONS },
          defaultValue: 1,
          fieldName: 'status',
          label: $t('system.status'),
        },
        { component: 'Input', fieldName: 'remarks', label: $t('system.remarks') },
      ],
      toFormValues: (ctx) => ({
        ip: ctx.row?.ip ?? '',
        remarks: ctx.row?.remarks ?? '',
        status: Number(ctx.row?.status ?? 1),
      }),
      toSubmit: (values, ctx) => ({
        id: ctx.row?.id,
        ip: values.ip ?? '',
        remarks: values.remarks ?? '',
        status: Number(values.status ?? 1),
      }),
    },
    nodePrefix: 'system.ip',
    pagination: true,
    resource: 'ip',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.ip/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.ip/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('ip', $t('system.ipAddress')),
      textSearch('remarks', $t('system.remarks')),
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.ipAllowlist'),
    toolbarActions: [
      { key: 'add', label: $t('system.addIP'), node: 'system.ip/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.ip/del', type: 'danger' },
    ],
  };

  /** 快捷入口（排序行内保存） */
  const quickModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', title: 'ID', width: 70 },
      { field: 'title', minWidth: 120, title: $t('system.permissionName') },
      { field: 'icon', slots: { default: 'configured_icon' }, title: $t('system.icon'), width: 75 },
      { field: 'href', minWidth: 160, title: $t('system.shortcutURL') },
      {
        editRender: { name: 'input' },
        field: 'sort',
        title: $t('system.sortOrder'),
        width: 130,
      },
      { field: 'status', slots: { default: 'status' }, title: $t('system.status'), width: 90 },
      { field: 'remark', minWidth: 140, title: $t('system.remarks') },
      actionColumn(110),
    ],
    form: {
      schema: () => [
        {
          component: 'Input',
          fieldName: 'title',
          label: $t('system.permissionName'),
          rules: 'required',
        },
        {
          component: 'Input',
          fieldName: 'href',
          label: $t('system.shortcutURL'),
          rules: 'required',
        },
        { component: IconFieldComp, fieldName: 'icon', label: $t('system.icon') },
        {
          component: 'InputNumber',
          defaultValue: 0,
          fieldName: 'sort',
          label: $t('system.sortOrder'),
        },
        { component: 'Input', fieldName: 'remark', label: $t('system.remarks') },
      ],
      toFormValues: (ctx) => ({
        href: ctx.row?.href ?? '',
        icon: ctx.row?.icon ?? '',
        remark: ctx.row?.remark ?? '',
        sort: Number(ctx.row?.sort ?? 0),
        title: ctx.row?.title ?? '',
      }),
      toSubmit: (values, ctx) => {
        const data: Record<string, any> = {
          href: values.href ?? '',
          icon: values.icon ?? '',
          remark: values.remark ?? '',
          sort: Number(values.sort ?? 0),
          title: values.title ?? '',
        };
        if (ctx.mode === 'edit') {
          data.id = ctx.row?.id;
        }
        return data;
      },
    },
    nodePrefix: 'system.quick',
    inlineSortField: 'sort',
    pagination: true,
    resource: 'quick',
    rowActions: [
      { key: 'edit', label: $t('system.edit'), node: 'system.quick/edit' },
      { key: 'del', label: $t('system.delete'), node: 'system.quick/del', type: 'danger' },
    ],
    title: $t('system.shortcuts'),
    toolbarActions: [
      { key: 'add', label: $t('system.addShortcut'), node: 'system.quick/add', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.quick/del', type: 'danger' },
    ],
  };

  /** 上传管理（列表+删除+直传；记录搜索仅超管支持 uid，见 TODO） */
  const uploadModule: ModuleConfig = {
    columns: [
      { title: '#', type: 'seq', width: 50 },
      { title: '', type: 'checkbox', width: 45 },
      { field: 'id', sortable: true, title: 'ID', width: 70 },
      { minWidth: 90, showOverflow: false, slots: { default: 'thumb' }, title: $t('system.file'), width: 100 },
      { field: 'username', title: $t('system.user'), width: 100 },
      { field: 'upload_type_text', title: $t('system.storageLocation'), width: 90 },
      { field: 'status_text', title: $t('system.usageStatus'), width: 90 },
      { field: 'image_info', minWidth: 140, title: $t('system.imageInformation') },
      { field: 'url', minWidth: 180, title: $t('system.savedPath') },
      { field: 'original_name', minWidth: 160, title: $t('system.originalFilename') },
      { field: 'mime', minWidth: 120, title: $t('system.mimeType') },
      { field: 'ext', title: $t('system.extension'), width: 70 },
      { field: 'create_time', sortable: true, title: $t('system.uploadedAt'), width: 170 },
      actionColumn(75),
    ],
    nodePrefix: 'system.upload',
    pagination: true,
    resource: 'upload',
    rowActions: [
      { key: 'del', label: $t('system.delete'), node: 'system.upload/del', type: 'danger' },
    ],
    searchFields: [
      textSearch('original_name', $t('system.originalFilename')),
      textSearch('url', $t('system.savedPath')),
      textSearch('mime', $t('system.mimeType')),
      {
        component: 'Select',
        componentProps: { options: UPLOAD_TYPE_OPTIONS, placeholder: $t('system.storageLocation') },
        field: 'upload_type',
        label: $t('system.storageLocation'),
      },
      {
        component: 'Select',
        componentProps: { options: UPLOAD_STATUS_OPTIONS, placeholder: $t('system.usageStatus') },
        field: 'status',
        label: $t('system.usageStatus'),
      },
      TIME_SEARCH_FIELD,
    ],
    title: $t('system.uploads'),
    toolbarActions: [
      // 上传动作节点沿用旧后台 Index::upload 的登记节点
      { key: 'uploadFile', label: $t('system.uploadFile'), node: 'index/upload', type: 'primary' },
      { key: 'batchDel', label: $t('system.deleteSelected'), node: 'system.upload/del', type: 'danger' },
    ],
  };

  // TODO 用户列表 uid 搜索仅超管有效（非超管后端强制只看自己），当前未读 userInfo.is_super
  //      前端无法判断是否展示该搜索项，后端补充用户信息字段后再接入
  /** 按资源名取模块配置（config 为独立面板；download 已移到顶栏下载图标，不在表格配置内） */
  return {
    dept: deptModule,
    ip: ipModule,
    log: logModule,
    menu: menuModule,
    node: nodeModule,
    notice: noticeModule,
    post: postModule,
    quick: quickModule,
    role: roleModule,
    upload: uploadModule,
    user: userModule,
  };

}
