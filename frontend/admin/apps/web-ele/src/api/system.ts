/**
 * 系统管理模块接口层（用户/角色/部门/岗位/菜单/节点/日志/公告/IP/快捷入口/上传/图标/下载/配置）
 *
 * 接口约定（与后端共同遵守）：
 * - 路径为 ThinkPHP 多级控制器点号形式 /system.{resource}/{action}（如 /system.user/index、/system.role/add），
 *   与权限节点（system.user/index 等）一一对应；下拉选项接口固定为 GET /system.option/index
 * - 除注明 GET 外操作均为 POST
 * - 列表 index 返回 data: {items, total}，查询参数沿用旧后台格式 {page, limit, search: {...}}
 * - 操作 action 大小写与旧控制器一致（refreshNode、clearNode 等）
 * - 无通用 GET 详情；仅日志详情 log/detail（POST）与用户编辑回显 user/edit（GET ?id=N）
 * - 业务失败时由 request.ts 全局拦截器统一弹出错误提示，这里只负责抛出，不重复弹
 */
import { requestClient } from '#/api/request';

/** 列表通用载荷：items 当前页数据 + total 总数 */
export interface SystemListResult<T = Record<string, any>> {
  items: T[];
  total: number;
}

/** 列表查询参数（旧后台格式） */
export interface SystemListParams {
  /** 页码（默认1） */
  page?: number;
  /** 每页条数（后端上限100） */
  limit?: number;
  /** 搜索条件，键名与旧后台搜索表单一致 */
  search?: Record<string, any>;
  /** 排序字段（后端白名单校验，默认 id） */
  sortField?: string;
  /** 排序方向 */
  sortType?: 'asc' | 'desc';
}

/** 下拉选项结构（/system/option 返回的元素） */
export interface SystemOption {
  name: string;
  value: number | string;
}

/** 下拉选项附加查询参数（与旧后台 Option 控制器参数一致） */
export interface SystemOptionParams {
  /** 回显的已选 id（逗号分隔），编辑回显时服务端并入首页返回 */
  include?: string;
  /** 上级账号候选排除的 id */
  exclude_id?: number;
  /** 岗位选项按部门过滤 */
  dept_id?: number;
  /** 部门选项按上级部门口径（首项"顶级部门"，含分支剪除） */
  pid_mode?: number;
  /** 管理员选项按上级账号候选口径（仅超管开放全部启用账号） */
  scope?: number;
}

/**
 * 拼接系统模块接口地址（ThinkPHP 多级控制器点号形式）
 * @param resource 资源名（user/role/dept/post/menu/node/log/notice/ip/quick/upload/icon/download/config）
 * @param action 操作名（index/add/edit/status/del/sort/detail/refreshNode/clearNode/upload/files/config）
 */
export function sysUrl(resource: string, action: string): string {
  return `/system.${resource}/${action}`;
}

/**
 * 通用列表查询（POST /system/{resource}/index）
 * @param resource 资源名
 * @param params 查询参数（旧格式 page/limit/search）
 */
export async function fetchSystemList<T = Record<string, any>>(
  resource: string,
  params: SystemListParams,
): Promise<SystemListResult<T>> {
  return requestClient.post<SystemListResult<T>>(sysUrl(resource, 'index'), params);
}

/**
 * 通用操作提交（POST /system/{resource}/{action}）
 * @param resource 资源名
 * @param action 操作名（add/edit/status/del/sort/detail/refreshNode/clearNode/getNodeList 等）
 * @param data 提交数据
 */
export async function submitSystemAction<T = any>(
  resource: string,
  action: string,
  data: Record<string, any> = {},
): Promise<T> {
  return requestClient.post<T>(sysUrl(resource, action), data);
}

/**
 * 获取用户编辑回显（GET /system/user/edit?id=N）
 * 返回 {admin: 原始记录(含role/dept/post的id、status、data_scope、pid、head_img相对路径), pid_self, is_super}
 * @param id 用户id
 */
export function fetchUserEditDetail(id: number) {
  return requestClient.get<{
    admin: Record<string, any>;
    is_super: boolean;
    pid_self: number;
  }>(sysUrl('user', 'edit'), { params: { id } });
}

/** 编辑部门时读取原始名称，避免把树形缩进存回数据库。 */
export function fetchDeptEditDetail(id: number) {
  return requestClient.get<{ row: Record<string, any> }>(sysUrl('dept', 'edit'), {
    params: { id },
  });
}

/**
 * 下拉选项查询（GET /system.option/index）
 * data 直接是 [{value, name}] 数组（非分页对象，按当前页渲染）
 * @param type 选项类型 admin|role|dept|post
 * @param params 附加参数（include/exclude_id/dept_id/pid_mode/scope）
 */
export function fetchSystemOption(
  type: string,
  params: SystemOptionParams = {},
): Promise<SystemOption[]> {
  return requestClient.get<SystemOption[]>('/system.option/index', {
    params: { type, ...params },
  });
}

/**
 * 读取全部配置键值对（GET /system.config/edit 主路径 /system/config/edit，GET/POST 同路径）
 * data 直接是 k/v 对象
 */
export function fetchSystemConfig(): Promise<Record<string, string>> {
  return requestClient.get<Record<string, string>>(sysUrl('config', 'edit'));
}

/**
 * 保存配置（POST /system/config/edit，body 为键值对象，后端白名单过滤）
 * @param data 键值对象
 */
export function saveSystemConfig(data: Record<string, string>): Promise<void> {
  return requestClient.post(sysUrl('config', 'edit'), data);
}

/**
 * 上传文件（POST /system/upload/upload，multipart 字段名 file）
 * 成功 data 为 {url: 通用相对路径(提交表单存这个), full_url: 可直接显示的完整地址}
 * @param file 文件对象
 * @param type 业务分目录标识：commodity商品封面 / pay支付图标 / avatar头像 / logo_image、favicon品牌图，可不传走 common
 */
export function uploadSystemFile(file: File, type?: string) {
  // 复用上传器覆盖默认 JSON 请求头，由浏览器生成 multipart boundary。
  return requestClient.upload<{ full_url?: string; url: string }>(
    sysUrl('upload', 'upload'),
    { file, ...(type ? { type } : {}) },
  );
}

/** 上传配置（GET /system/upload/config）：data.prefix 为文件地址前缀（相对路径拼完整地址用） */
export interface UploadConfig {
  prefix?: string;
}

let uploadConfigPromise: null | Promise<UploadConfig> = null;

/**
 * 获取上传配置（模块内缓存，避免重复请求）
 * @returns 含 prefix 的配置对象
 */
export function fetchUploadConfig(): Promise<UploadConfig> {
  uploadConfigPromise ??= requestClient.get<UploadConfig>(
    sysUrl('upload', 'config'),
  );
  return uploadConfigPromise;
}

/**
 * 素材库图片列表（POST /system/upload/files）
 * @param params 分页与搜索参数（search.original_name 按文件原名模糊）
 */
export function fetchUploadFiles(params: {
  limit?: number;
  page?: number;
  search?: { original_name?: string };
}): Promise<SystemListResult> {
  return requestClient.post<SystemListResult>(sysUrl('upload', 'files'), params);
}

/**
 * 相对路径转完整访问地址（用于表单值/素材库图片的预览）
 * @param path 文件路径（http 开头或 / 开头原样返回；其余用上传配置 prefix 拼接，缺省按站点根路径兜底）
 */
export async function toFileUrl(path: string): Promise<string> {
  const raw = (path ?? '').trim();
  if (!raw || /^https?:\/\//i.test(raw) || raw.startsWith('/')) {
    return raw;
  }
  try {
    const { prefix } = await fetchUploadConfig();
    if (prefix) {
      return `${prefix.replace(/\/+$/, '')}/${raw}`;
    }
  } catch {
    // 配置接口失败时按站点根路径兜底展示，不阻断表单使用
  }
  return `/${raw}`;
}
