<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Page } from '@vben/common-ui';
import { useAccessStore } from '@vben/stores';
import {
  ElAlert, ElButton, ElDatePicker, ElDescriptions, ElDescriptionsItem, ElDialog,
  ElForm, ElFormItem, ElImage, ElInput, ElInputNumber, ElMessage, ElMessageBox, ElOption,
  ElPagination, ElSelect, ElSwitch, ElTable, ElTableColumn, ElTag,
} from 'element-plus';
import { exportTrade, fetchPayDetail, fetchTradeList, submitTradeAction, type TradeResource } from '#/api/shop-trade';
import { hasNode } from '#/views/system/management/modules';
import UploadField from '#/views/system/management/upload-field.vue';

const props = defineProps<{ resource: TradeResource }>();
// 订单发货时会同时出现三个窄链接按钮；账单没有行操作，不分配宽度。
const actionColumnWidths: Record<Exclude<TradeResource, 'bill'>, number> = { order: 130, pay: 155, recharge: 75, withdraw: 110 };
const route = useRoute();
/** 各业务的状态值含义不同，按业务分别映射，避免将驳回误标成成功。 */
function statusTagType(resource: TradeResource, value: unknown): 'danger' | 'info' | 'success' | 'warning' {
  const types: Partial<Record<TradeResource, Array<'danger' | 'info' | 'success' | 'warning'>>> = {
    order: ['info', 'warning', 'success', 'info', 'warning', 'info'],
    recharge: ['warning', 'success'],
    withdraw: ['warning', 'success', 'danger'],
  };
  return types[resource]?.[Number(value)] ?? 'info';
}
const titles = { order: '订单管理', bill: '账单管理', recharge: '充值记录', withdraw: '提现管理', pay: '支付方式' };
const statuses: Record<string, string[]> = { order: ['待支付', '已支付待发货', '已发货', '已关闭', '待确认退款', '已退款'], recharge: ['待支付', '已支付'], withdraw: ['处理中', '已打款', '已驳回'] };
const scenes: Record<string, string> = { order: '购买商品', order_refund: '购买退款', recharge: '余额充值', gift: '充值赠送', commission: '推广佣金', withdraw: '余额提现', withdraw_refund: '提现退回', adjust: '后台调整' };
const fields: Record<TradeResource, [string, string][]> = {
  order: [['trade_no','订单号'],['commodity_name','商品名称'],['sku_name','规格'],['card_id','预选卡'],['card_num','数量'],['pay_amount','实付'],['pay_name','支付方式'],['contact','联系方式'],['username','会员'],['create_time_text','下单时间'],['pay_time_text','支付时间']],
  bill: [['username','会员'],['type_text','收支'],['scene_text','场景'],['amount','变动金额'],['balance','变动后余额'],['log','说明'],['relation_id','关联单据'],['create_time_text','时间']],
  recharge: [['trade_no','充值单号'],['username','会员'],['amount','充值金额'],['gift','赠送'],['pay_cost','手续费'],['pay_amount','实付'],['pay_name','支付方式'],['pay_trade_no','平台流水'],['ip','IP'],['create_time_text','创建时间']],
  withdraw: [['trade_no','提现单号'],['username','会员'],['amount','申请金额'],['fee','手续费'],['real_amount','实付金额'],['type_name','收款方式'],['account_mask','收款账号'],['message','备注'],['create_time_text','申请时间']],
  pay: [['name','名称'],['code','代码'],['type_text','类型'],['channel_text','渠道'],['cost_text','手续费'],['min_amount','最低金额'],['max_amount','最高金额'],['sort','排序']]
};
const search = reactive<Record<string, any>>({});
const applied = ref<Record<string, any>>({});
const timeRange = ref<string[]>([]);
const rows = ref<any[]>([]);
const total = ref(0);
const page = ref(1);
const limit = ref(20);
const loading = ref(false);
const busy = ref(false);
const detailVisible = ref(false);
const detail = ref<any>({});
const payVisible = ref(false);
const payForm = reactive<Record<string, any>>({});

/** 交易节点和后台权限节点采用相同的大小写、下划线归一规则。 */
function can(action: string) {
  const normalize = (value: string) => value.toLowerCase().replaceAll('_', '');
  return (useAccessStore().accessCodes ?? []).some((code) => normalize(String(code)) === normalize(`shop.${props.resource}/${action}`));
}
let latestQuery = 0;
/** 保存已应用的筛选供导出使用；切换待办时旧请求不能覆盖新结果。 */
async function query(reset = false) {
  if (reset) { page.value = 1; applied.value = { ...search, time: timeRange.value?.length === 2 ? timeRange.value.join(' - ') : '' }; }
  const queryId = ++latestQuery;
  loading.value = true;
  try {
    const result = await fetchTradeList(props.resource, { page: page.value, limit: limit.value, search: applied.value });
    if (queryId === latestQuery) {
      rows.value = result.items;
      total.value = result.total;
    }
  } finally {
    if (queryId === latestQuery) loading.value = false;
  }
}
/** 确认后提交资金或删除操作，防止重复提交。 */
async function perform(action: string, data: Record<string, any>, prompt: string) {
  try { await ElMessageBox.confirm(prompt, '请确认', { type: 'warning' }); } catch { return; }
  busy.value = true;
  try { await submitTradeAction(props.resource, action, data); ElMessage.success('操作成功'); await query(); return true; } finally { busy.value = false; }
}
/** 加载订单详情，退款权限与状态由服务端再次判断。 */
async function showDetail(id: number) { detail.value = await submitTradeAction('order', 'detail', { id }); detailVisible.value = true; }
/** 购买、退款与佣金流水的关联 ID 指向订单；其他流水指向不同业务表。 */
function hasRelatedOrder(row: any) {
  return ['order', 'order_refund', 'commission'].includes(row.scene) && Number(row.relation_id) > 0;
}
/** 订单状态值统一翻译，避免详情中残留数字。 */
const orderStatusText: Record<string, string> = {
  '0': '待支付', '1': '已支付待发货', '2': '已发货', '3': '已关闭', '4': '待确认退款', '5': '已退款',
};
/** 秒级 bigint 时间格式化为 Y-m-d H:i:s；0 或空表示未发生，显示占位符。 */
function formatUnixSeconds(value: unknown): string {
  const seconds = Math.floor(Number(value) || 0);
  if (seconds <= 0) return '-';
  const date = new Date(seconds * 1000);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}
/** 详情只按业务表头和固定顺序展示，避免把数据库字段名或内部字段暴露给管理员。 */
const detailFields: [string, string][] = [
  ['trade_no', '订单号'], ['commodity_name', '商品名称'], ['sku_name', '规格'], ['username', '会员'],
  ['card_id', '预选卡密'], ['card_num', '购买数量'], ['unit_price', '成交单价'], ['amount', '商品金额'],
  ['coupon_money', '优惠券抵扣'], ['pay_cost', '支付手续费'], ['pay_amount', '应付金额'],
  ['pay_name', '支付方式'], ['pay_trade_no', '平台支付流水'], ['status', '订单状态'],
  ['secret', '发货内容'], ['contact', '联系方式'], ['rebate', '推广佣金'], ['ip', '下单IP'],
  ['create_time', '下单时间'], ['pay_time', '支付时间'], ['delivery_time', '发货时间'], ['update_time', '更新时间'],
];
/** 把详情行转成中文表头；自动时间戳已是格式化字符串，业务时间按秒转换，未发生显示占位符。 */
function detailRows(row: any) {
  return detailFields.map(([key, label]) => {
    const value = row?.[key];
    const display = key === 'status'
      ? orderStatusText[String(value)] ?? value
      : ['pay_time', 'delivery_time'].includes(key)
        ? formatUnixSeconds(value)
        : ['secret', 'commodity_name', 'contact', 'pay_trade_no'].includes(key)
          ? String(value ?? '').replace(/\s/g, ' ') || '-'
          : (value ?? '-');
    return { key, label, value: display };
  });
}
/** 发货允许人工填写内容，自动发卡使用独立确认。 */
async function deliver(row: any, retry: boolean) {
  let secret = '';
  if (!retry) { try { const result = await ElMessageBox.prompt('请输入发货内容', '手动发货', { inputType: 'textarea', inputValidator: (v) => !!v?.trim() || '请输入发货内容' }); secret = result.value; } catch { return; } }
  await perform('deliver', { id: row.id, mode: retry ? 1 : 0, secret }, retry ? '确认重试自动发卡？' : '确认向买家发送所填内容？');
}
/** 退款登记与在线退款确认均先核对实付凭证，不向网关发起退款。 */
async function refund(action: 'start' | 'confirm') {
  const row = detail.value.row;
  let data: Record<string, any> = { id: row.id, action };
  try {
    if (action === 'start') { const result = await ElMessageBox.prompt('请输入退款原因', '登记整单退款', { inputType: 'textarea', inputValidator: (v) => !!v?.trim() || '请输入退款原因' }); data.reason = result.value; }
    else { const amount = await ElMessageBox.prompt(`请核对平台已退款金额，订单实付 ${row.pay_amount}`, '确认平台退款', { inputValidator: (v) => /^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/.test(v || '') || '请输入有效金额' }); const gateway = await ElMessageBox.prompt('请输入平台退款流水号', '确认平台退款', { inputValidator: (v) => !!v?.trim() || '请输入流水号' }); data = { ...data, amount: amount.value, gateway_no: gateway.value }; }
  } catch { return; }
  if (await perform('refund', data, action === 'start' ? '确认登记整单退款？余额支付将直接退回余额，在线支付需先在平台退款。' : '确认平台已经退款，且金额和流水号均已核对？')) await showDetail(row.id);
}
/** 提现打款为线下操作，驳回将退还余额。 */
async function audit(row: any, action: 'approve' | 'reject') {
  let message = '';
  try { const result = await ElMessageBox.prompt(action === 'approve' ? '确认线下打款后可填写备注' : '请输入驳回原因', action === 'approve' ? '标记已打款' : '驳回申请', { inputType: 'textarea', inputValidator: (v) => action === 'approve' || !!v?.trim() || '请输入驳回原因' }); message = result.value || ''; } catch { return; }
  await perform(action, { id: row.id, message }, action === 'approve' ? '确认已在线下完成打款？此操作不会自动转账。' : '确认驳回并退还会员余额？');
}
/** 编辑只回显网关和商户号，密钥留空表示沿用原值。 */
async function editPay(row?: any) {
  Object.keys(payForm).forEach((key) => delete payForm[key]);
  Object.assign(payForm, { type: 1, channel: 'alipay', icon: '', cost: 0, cost_type: 0, min_amount: 0, max_amount: 0, sort: 0, status: 1, config_key: '' });
  if (row) { const result = await fetchPayDetail(row.id); Object.assign(payForm, result.row, { config_api_url: result.config.api_url, config_pid: result.config.pid, has_key: result.config.has_key, config_key: '' }); for (const key of ['type', 'cost', 'cost_type', 'min_amount', 'max_amount', 'sort', 'status']) payForm[key] = Number(payForm[key]); }
  payVisible.value = true;
}
/** 密钥仅在当前表单中短暂持有，提交后立即清空。 */
async function savePay() {
  // 图标对所有支付方式必选（服务端同样校验），先在本端提示避免整表提交后才报错
  if (!payForm.icon) {
    ElMessage.warning('请上传支付图标');
    return;
  }
  busy.value = true;
  try { const { has_key, ...data } = payForm; await submitTradeAction('pay', data.id ? 'edit' : 'add', data); payVisible.value = false; ElMessage.success('保存成功'); await query(); } finally { payForm.config_key = ''; busy.value = false; }
}
/** 导出错误可能以 JSON Blob 返回，必须提示而不是下载错误文件。 */
async function download() { try { await exportTrade(props.resource as 'order' | 'bill', applied.value); } catch (error: any) { ElMessage.error(error.message || '导出失败'); } }
const supportsTaskStatus = props.resource === 'order' || props.resource === 'withdraw';

/** 待办链接从第一页开始，只按链接状态过滤；没有状态的菜单入口显示全部。 */
function applyRouteStatus() {
  for (const key of Object.keys(search)) delete search[key];
  timeRange.value = [];
  const status = route.query.status;
  if (typeof status === 'string' && /^\d$/.test(status) && statuses[props.resource]?.[Number(status)]) {
    search.status = status;
  }
  return query(true);
}

watch(() => route.query.status, () => {
  if (supportsTaskStatus && route.name === `Shop-${props.resource}`) return applyRouteStatus();
});
onMounted(() => supportsTaskStatus ? applyRouteStatus() : query());
</script>

<template>
  <Page :title="titles[resource]">
    <div class="rounded bg-white p-4 dark:bg-neutral-900">
      <el-form v-if="resource !== 'pay'" inline @submit.prevent="query(true)">
        <el-form-item v-if="resource !== 'bill'" label="单号"><el-input v-model="search.trade_no" clearable /></el-form-item>
        <el-form-item label="会员ID"><el-input v-model="search.user_id" clearable /></el-form-item>
        <el-form-item v-if="resource === 'order'" label="商品ID"><el-input v-model="search.commodity_id" clearable /></el-form-item>
        <el-form-item v-if="resource === 'order'" label="联系方式"><el-input v-model="search.contact" clearable /></el-form-item>
        <el-form-item v-if="resource === 'bill'" label="用户名"><el-input v-model="search.username" clearable /></el-form-item>
        <el-form-item v-if="resource === 'bill'" label="关联单据"><el-input v-model="search.relation_id" clearable /></el-form-item>
        <el-form-item v-if="resource === 'bill'" label="收支"><el-select v-model="search.type" clearable style="width:110px"><el-option label="支出" value="0" /><el-option label="收入" value="1" /></el-select></el-form-item>
        <el-form-item v-if="resource === 'bill'" label="场景"><el-select v-model="search.scene" clearable style="width:130px"><el-option v-for="(label, value) in scenes" :key="value" :label="label" :value="value" /></el-select></el-form-item>
        <el-form-item v-if="statuses[resource]" label="状态"><el-select v-model="search.status" clearable style="width:150px"><el-option v-for="(label, value) in statuses[resource]" :key="value" :label="label" :value="String(value)" /></el-select></el-form-item>
        <el-form-item v-if="resource !== 'withdraw'" label="时间"><el-date-picker v-model="timeRange" type="datetimerange" value-format="YYYY-MM-DD HH:mm:ss" range-separator="至" start-placeholder="开始" end-placeholder="结束" /></el-form-item>
        <el-form-item><el-button type="primary" native-type="submit">查询</el-button><el-button @click="Object.keys(search).forEach(k => delete search[k]); timeRange = []; query(true)">重置</el-button></el-form-item>
      </el-form>
      <div class="mb-3"><el-button v-if="(resource === 'order' || resource === 'bill') && can('export')" @click="download">导出已筛选 CSV</el-button><el-button v-if="resource === 'pay' && can('add')" type="primary" @click="editPay()">新增支付方式</el-button></div>
      <el-table v-loading="loading" :data="rows" border>
        <el-table-column prop="id" label="ID" width="75" />
        <el-table-column v-if="resource === 'pay'" label="图标" width="70">
          <template #default="{ row }">
            <el-image
              v-if="row.icon_url"
              :preview-src-list="[row.icon_url]"
              :src="row.icon_url"
              class="h-8 w-8 rounded-sm"
              fit="cover"
              preview-teleported
            />
            <span v-else class="text-xs text-muted-foreground">无</span>
          </template>
        </el-table-column>
        <el-table-column v-for="field in fields[resource]" :key="field[0]" :prop="field[0]" :label="field[1]" :min-width="['trade_no', 'create_time_text', 'pay_time_text', 'commodity_name', 'contact'].includes(field[0]) ? 180 : field[0] === 'log' ? 220 : 120" :show-overflow-tooltip="!['trade_no', 'commodity_name', 'contact', 'create_time_text', 'pay_time_text', 'log', 'username', 'relation_id', 'relation_trade_no'].includes(field[0])">
          <template #default="{ row }">
            <span v-if="resource === 'bill' && field[0] === 'relation_id'">{{ row.relation_id || '-' }} <el-button v-if="hasRelatedOrder(row) && hasNode('shop.order/detail')" link type="primary" @click="showDetail(Number(row.relation_id))">查看</el-button></span>
            <span v-else-if="['commodity_name', 'contact', 'log', 'trade_no', 'create_time_text', 'pay_time_text', 'username'].includes(field[0])" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ field[0] === 'username' && !row.username ? (Number(row.user_id) ? `会员 #${row.user_id}` : '游客') : row[field[0]] }}</span>
            <span v-else>{{ row[field[0]] }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="resource !== 'bill'" label="状态" min-width="110"><template #default="{ row }">
          <el-tag v-if="resource === 'pay'" :type="Number(row.status) ? 'success' : 'info'">{{ Number(row.status) ? '启用' : '停用' }}</el-tag>
          <el-tag v-else-if="resource === 'recharge'" :type="statusTagType(resource, row.status)">{{ statuses.recharge?.[Number(row.status)] ?? row.status }}</el-tag>
          <el-tag v-else-if="resource === 'withdraw'" :type="statusTagType(resource, row.status)">{{ statuses.withdraw?.[Number(row.status)] ?? row.status }}</el-tag>
          <el-tag v-else :type="statusTagType(resource, row.status)">{{ statuses[resource]?.[Number(row.status)] ?? row.status }}</el-tag>
        </template></el-table-column>
        <el-table-column v-if="resource !== 'bill'" label="操作" fixed="right" :width="actionColumnWidths[resource]"><template #default="{ row }">
          <div class="flex flex-wrap items-center gap-1.5 [&>.el-button]:!m-0 [&>.el-button]:!px-0">
          <el-button v-if="resource === 'order' && can('detail')" link type="primary" @click="showDetail(row.id)">详情</el-button>
          <el-button v-if="resource === 'order' && Number(row.status) === 1 && can('deliver')" link type="primary" @click="deliver(row, false)">发货</el-button>
          <el-button v-if="resource === 'order' && Number(row.status) === 1 && can('deliver')" link type="primary" @click="deliver(row, true)">重试发卡</el-button>
          <el-button v-if="resource === 'order' && Number(row.status) === 0 && can('close')" link type="warning" :disabled="busy" @click="perform('close', {id: row.id}, '确认关闭待支付订单并释放占用资源？')">关单</el-button>
          <el-button v-if="resource === 'withdraw' && Number(row.status) === 0 && can('approve')" link type="primary" @click="audit(row, 'approve')">打款</el-button>
          <el-button v-if="resource === 'withdraw' && Number(row.status) === 0 && can('reject')" link type="warning" @click="audit(row, 'reject')">驳回</el-button>
          <el-button v-if="resource === 'pay' && can('edit')" link type="primary" @click="editPay(row)">编辑</el-button>
          <el-button v-if="resource === 'pay' && can('status')" link :type="Number(row.status) ? 'warning' : 'success'" @click="perform('status', {id: row.id, status: Number(row.status) ? 0 : 1}, `确认${Number(row.status) ? '停用' : '启用'}该支付方式？`)">{{ Number(row.status) ? '停用' : '启用' }}</el-button>
          <el-button v-if="can('del') && ((resource === 'order' && Number(row.status) === 3) || (resource === 'recharge' && Number(row.status) !== 1) || (resource === 'withdraw' && Number(row.status) !== 0) || (resource === 'pay' && Number(row.id) !== 1))" link type="danger" :disabled="busy" @click="perform('del', {id: row.id}, '确认删除该记录？删除后不可恢复。')">删除</el-button>
          </div>
        </template></el-table-column>
      </el-table>
      <el-pagination v-model:current-page="page" v-model:page-size="limit" class="mt-4" :total="total" :page-sizes="[20, 50, 100]" layout="total, sizes, prev, pager, next" @current-change="query()" @size-change="page = 1; query()" />
    </div>
    <el-dialog v-model="detailVisible" title="订单详情与支付凭证" width="720px" destroy-on-close>
      <el-descriptions v-if="detail.row" :column="2" border><el-descriptions-item v-for="item in detailRows(detail.row)" :key="item.key" :label="item.label">{{ item.value }}</el-descriptions-item></el-descriptions>
      <el-descriptions v-if="detail.purchase_data?.length" title="买家购买信息" :column="1" border class="mt-3">
        <el-descriptions-item v-for="field in detail.purchase_data" :key="field.id" :label="field.label"><span style="white-space: pre-wrap; overflow-wrap: anywhere">{{ field.value || '未填写' }}</span></el-descriptions-item>
      </el-descriptions>
      <el-alert class="mt-3" :title="detail.payment?.text || '无实付凭证'" type="info" :closable="false" />
      <p v-if="detail.refundEvidence">退款凭证：{{ detail.refundEvidence }}</p>
      <template #footer><el-button v-if="detail.showStartRefund && can('refund')" type="danger" :disabled="busy" @click="refund('start')">登记整单退款</el-button><el-button v-if="detail.showConfirmRefund && can('refund')" type="danger" :disabled="busy" @click="refund('confirm')">确认平台退款</el-button><el-button @click="detailVisible = false; detail = {}">关闭</el-button></template>
    </el-dialog>
    <el-dialog v-model="payVisible" :title="payForm.id ? '编辑支付方式' : '新增支付方式'" width="600px" destroy-on-close @closed="payForm.config_key = ''">
      <el-form label-width="120px">
        <el-form-item label="图标" required><UploadField v-model="payForm.icon" folder="pay" /></el-form-item>
        <template v-if="Number(payForm.type) !== 0"><el-form-item label="名称"><el-input v-model="payForm.name" maxlength="32" /></el-form-item><el-form-item label="支付代码"><el-input v-model="payForm.code" placeholder="2-32位小写字母、数字或下划线" /></el-form-item><el-form-item label="渠道"><el-select v-model="payForm.channel"><el-option label="支付宝" value="alipay" /><el-option label="微信支付" value="wxpay" /><el-option label="QQ钱包" value="qqpay" /></el-select></el-form-item><el-form-item label="网关地址"><el-input v-model="payForm.config_api_url" placeholder="https://" /></el-form-item><el-form-item label="商户ID"><el-input v-model="payForm.config_pid" /></el-form-item><el-form-item label="商户密钥"><el-input v-model="payForm.config_key" type="password" autocomplete="new-password" :placeholder="payForm.has_key ? '已设置，留空沿用原密钥' : '请输入密钥'" /></el-form-item><el-form-item label="手续费"><el-input-number v-model="payForm.cost" :min="0" :precision="3" /><el-select v-model="payForm.cost_type" style="width:100px"><el-option label="固定金额" :value="0" /><el-option label="百分比" :value="1" /></el-select></el-form-item><el-form-item label="最低金额"><el-input-number v-model="payForm.min_amount" :min="0" :precision="2" /></el-form-item><el-form-item label="最高金额"><el-input-number v-model="payForm.max_amount" :min="0" :precision="2" /><span>0 表示不限</span></el-form-item></template>
        <el-form-item label="排序"><el-input-number v-model="payForm.sort" /></el-form-item><el-form-item label="状态"><el-switch v-model="payForm.status" :active-value="1" :inactive-value="0" /></el-form-item>
      </el-form><template #footer><el-button @click="payVisible = false">取消</el-button><el-button type="primary" :loading="busy" @click="savePay">保存</el-button></template>
    </el-dialog>
  </Page>
</template>
