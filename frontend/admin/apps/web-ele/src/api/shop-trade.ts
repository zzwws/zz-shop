import { requestClient } from '#/api/request';

export type TradeResource = 'bill' | 'order' | 'pay' | 'recharge' | 'withdraw';

/** 查询交易列表，筛选参数与旧后台保持一致。 */
export function fetchTradeList(resource: TradeResource, params: Record<string, any>) {
  return requestClient.post<{ items: any[]; total: number }>(`/shop.${resource}/index`, params);
}

/** 提交交易操作，业务错误由公共请求拦截器提示。 */
export function submitTradeAction(resource: TradeResource, action: string, data: Record<string, any>) {
  return requestClient.post<any>(`/shop.${resource}/${action}`, data);
}

/** 读取支付编辑配置，服务端不会返回原密钥。 */
export function fetchPayDetail(id: number) {
  return requestClient.get<any>('/shop.pay/edit', { params: { id } });
}

/** 迟到支付待对账与佣金冲销共用订单控制器的列表端点（POST，支持筛选与分页）。 */
export function fetchReconList(resource: 'commissionreversal' | 'latepay', params: Record<string, any>) {
  return requestClient.post<{ items: any[]; total: number }>(`/shop.order/${resource}`, params);
}

/** 对账处理动作：登记平台退款、核销、佣金重试与人工核销。 */
export function submitReconAction(action: string, data: Record<string, any>) {
  return requestClient.post<any>(`/shop.order/${action}`, data);
}


/** 导出使用已应用的筛选条件，并识别服务端返回的 JSON 错误。 */
export async function exportTrade(resource: 'bill' | 'order', search: Record<string, any>) {
  const response = await requestClient.post<any>(`/shop.${resource}/export`, { search }, { responseType: 'blob', responseReturn: 'raw' });
  const blob: Blob = response.data;
  if (blob.type.includes('json')) {
    const result = JSON.parse(await blob.text());
    throw new Error(result.message || result.msg || '导出失败');
  }
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `${resource}_${Date.now()}.csv`;
  link.click();
  URL.revokeObjectURL(url);
}
