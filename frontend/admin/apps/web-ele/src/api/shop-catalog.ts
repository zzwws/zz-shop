/** 商品目录接口，沿用后台多级控制器和统一请求拦截器。 */
import { requestClient } from '#/api/request';

export type CatalogResource = 'category' | 'commodity' | 'card' | 'coupon';

/** 根据业务权限读取商品、分类或规格的最小选项。 */
export function fetchCatalogOptions(scope: 'card' | 'commodity', commodityId = 0) {
  return requestClient.get<Record<string, any>[]>('/shop.catalog/options', { params: { scope, commodity_id: commodityId } });
}

interface CatalogPage {
  items: Record<string, any>[];
  total: number;
  purchase_fields_enabled?: boolean;
}

/** 分类列表同时返回未筛选的上级选项，编辑子级时不依赖当前搜索范围。 */
interface CategoryPage extends CatalogPage {
  shop_url: string;
  supports_hidden: boolean;
  tops: { id: number; name: string }[];
}

/** 查询目录列表，搜索字段按各控制器原样传递。 */
export function fetchCatalogList<T extends CatalogResource>(resource: T, params: Record<string, any>) {
  return requestClient.post<T extends 'category' ? CategoryPage : CatalogPage>(`/shop.${resource}/index`, params);
}

/** 提交目录操作；异常由统一请求拦截器提示。 */
export function submitCatalogAction<T = any>(resource: CatalogResource, action: string, data: Record<string, any> = {}): Promise<T> {
  return requestClient.post<T>(`/shop.${resource}/${action}`, data);
}

/** 编辑前读取完整数据，避免用列表字段覆盖未展示的配置。 */
export function fetchCatalogDetail(resource: CatalogResource, id: number) {
  return requestClient.get<{ row: Record<string, any> }>(`/shop.${resource}/edit`, { params: { id } });
}

/** 文件卡必须通过 multipart 上传，不能复用普通 JSON 提交。 */
export function uploadCardFile(file: File, data: Record<string, any>) {
  return requestClient.upload('/shop.card/file', { file, ...data });
}

/** 导出文本卡密时识别 blob 中的业务错误，避免下载错误信息。 */
export async function exportCards(data: Record<string, any>) {
  const response = await requestClient.post<any>('/shop.card/export', data, { responseType: 'blob', responseReturn: 'raw' });
  const blob: Blob = response.data;
  if (blob.type.includes('json')) {
    const result = JSON.parse(await blob.text());
    throw new Error(result.message || result.msg || '导出失败');
  }
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `cards_${Date.now()}.txt`;
  link.click();
  URL.revokeObjectURL(url);
}
