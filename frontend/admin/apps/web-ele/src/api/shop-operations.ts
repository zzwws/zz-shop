/** 店铺运营接口：列表与操作使用后端的点号控制器路径。 */
import { requestClient } from '#/api/request';

export type ShopResource = 'user' | 'level' | 'ticket' | 'message' | 'config';

/** 查询运营列表。 */
export function fetchShopList(resource: ShopResource, params: Record<string, any>) {
  return requestClient.post<{ items: any[]; total: number }>(`/shop.${resource}/index`, params);
}

/** 提交运营操作，业务错误由请求拦截器统一提示。 */
export function submitShopAction(resource: ShopResource, action: string, data: Record<string, any>) {
  return requestClient.post(`/shop.${resource}/${action}`, data);
}

/** 读取需要 GET 的详情和配置。 */
export function fetchShopDetail<T = any>(resource: ShopResource, action: string, params: Record<string, any> = {}) {
  return requestClient.get<T>(`/shop.${resource}/${action}`, { params });
}
