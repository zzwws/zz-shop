<script lang="ts" setup>
import type { EchartsUIType } from '@vben/plugins/echarts';

import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { usePreferences } from '@vben/preferences';
import { EchartsUI, useEcharts } from '@vben/plugins/echarts';
import { useAccessStore, useUserStore } from '@vben/stores';
import { ElAlert, ElButton, ElCard, ElTable, ElTableColumn } from 'element-plus';
import { requestClient } from '#/api/request';

interface ReportData {
  today_order: number;
  today_amount: number;
  unpaid: number;
  pending_delivery: number;
  pending_refund: number;
  pending_latepay: number;
  pending_withdraw: number;
  pending_ticket: number;
  today_user: number;
  total_user: number;
  today_recharge: number;
  daily: { day: string; orders: number; amount: number }[];
  top_sales: { id: number; name: string; sales: number; price: string }[];
}

const report = ref<ReportData>();
/** 公告标题片段：颜色等样式由服务端白名单解析，前端只负责渲染。 */
interface NoticeSegment {
  bold: boolean;
  color: null | string;
  italic: boolean;
  text: string;
  underline: boolean;
}
interface Notice {
  date: string;
  segments: NoticeSegment[];
  title: string;
  url: string;
}
const notices = ref<Notice[]>([]);
const noticeStatus = ref<'loading' | 'ok' | 'failed'>('loading');
const loading = ref(false);
const error = ref('');
const chartRef = ref<EchartsUIType>();
const metric = ref<'amount' | 'orders'>('amount');
const router = useRouter();
const access = useAccessStore();
const user = useUserStore();
const { isDark } = usePreferences();
const { renderEcharts } = useEcharts(chartRef);

/** 片段样式逐项拼接，未设置颜色时沿用控制台默认文字色。 */
function segmentStyle(segment: NoticeSegment): Record<string, string> {
  return {
    color: segment.color ?? '',
    'font-style': segment.italic ? 'italic' : '',
    'font-weight': segment.bold ? '600' : '',
    'text-decoration': segment.underline ? 'underline' : '',
  };
}

/** 金额按接口成交口径展示，不将手续费或成本误称利润。 */
function money(value: number | string): string {
  return Number(value).toFixed(2);
}

const tasks = computed(() => {
  if (!report.value) return [];
  const codes = new Set(access.accessCodes);
  return [
    { label: '待发货订单', value: report.value.pending_delivery, node: 'shop.order/index', path: '/shop/trade/order', status: '1' },
    { label: '待确认退款', value: report.value.pending_refund, node: 'shop.order/index', path: '/shop/trade/order', status: '4' },
    { label: '迟到支付待对账', value: report.value.pending_latepay, node: 'shop.order/latepay', path: '/shop/trade/latepay', status: '' },
    { label: '待处理提现', value: report.value.pending_withdraw, node: 'shop.withdraw/index', path: '/shop/trade/withdraw', status: '0' },
    { label: '待客服回复', value: report.value.pending_ticket, node: 'shop.ticket/index', path: '/shop/operations/ticket', status: '0' },
  ].map((item) => ({ ...item, allowed: codes.has(item.node) }));
});

/** 趋势仅展示单一量纲，避免成交金额与订单数共用纵轴。 */
async function drawTrend() {
  if (!report.value) return;
  await nextTick();
  const dark = isDark.value;
  await renderEcharts({
    color: [dark ? '#338ced' : '#2370cd'],
    grid: { left: 20, right: 24, top: 20, bottom: 12, containLabel: true },
    tooltip: { trigger: 'axis', axisPointer: { type: 'line' } },
    xAxis: { type: 'category', boundaryGap: false, data: report.value.daily.map((row) => row.day.slice(5)), axisLabel: { color: dark ? '#bec8d4' : '#596675' } },
    yAxis: { type: 'value', minInterval: metric.value === 'orders' ? 1 : undefined, axisLabel: { color: dark ? '#bec8d4' : '#596675' }, splitLine: { lineStyle: { color: dark ? '#394451' : '#e7ecf1' } } },
    series: [{ type: 'line', name: metric.value === 'amount' ? '成交金额（元）' : '成交订单（笔）', data: report.value.daily.map((row) => row[metric.value]), showSymbol: true, symbol: 'circle', symbolSize: 8, lineStyle: { width: 2 }, itemStyle: { color: dark ? '#338ced' : '#2370cd' } }],
  });
}

/** 接口失败时明确提示，不以零值或演示数据替代真实经营数据。 */
async function loadReport() {
  loading.value = true;
  error.value = '';
  try {
    report.value = await requestClient.get<ReportData>('/index/data');
    void drawTrend();
  } catch {
    report.value = undefined;
    error.value = '经营数据加载失败，请检查网络或稍后重试。';
  } finally {
    loading.value = false;
  }
}
watch([metric, isDark], drawTrend);
onMounted(() => {
  void loadReport();
  // 与经营统计独立请求，官网不可用不影响控制台其他内容。
  void requestClient.get<{ status: 'ok' | 'failed'; notices: Notice[] }>('/index/officialNotices')
    .then((result) => { notices.value = result.notices; noticeStatus.value = result.status; })
    .catch(() => { noticeStatus.value = 'failed'; });
});
</script>

<template>
  <div v-loading="loading" class="console-page">
    <header class="console-heading">
      <div><h1>控制台</h1><p>{{ user.userInfo?.realName || user.userInfo?.username || '管理员' }}，欢迎回来</p></div>
      <ElButton :loading="loading" @click="loadReport">刷新数据</ElButton>
    </header>
    <ElAlert v-if="error" :title="error" type="error" :closable="false" />
    <ElCard shadow="never">
      <div class="notice-heading"><strong>官网公告</strong><span v-if="noticeStatus === 'loading'">加载中</span><span v-else-if="noticeStatus === 'failed'">公告加载失败</span><span v-else-if="!notices.length">暂无公告</span></div>
      <ul v-if="notices.length" class="notice-list"><li v-for="(notice, index) in notices" :key="index"><component :is="notice.url ? 'a' : 'span'" :href="notice.url || undefined" :target="notice.url ? '_blank' : undefined" :rel="notice.url ? 'noopener noreferrer' : undefined"><span v-for="(segment, segIndex) in notice.segments" :key="segIndex" :style="segmentStyle(segment)">{{ segment.text }}</span></component><time>{{ notice.date }}</time></li></ul>
    </ElCard>
    <template v-if="report">
      <section aria-labelledby="today-title">
        <div class="section-heading"><h2 id="today-title">今日经营</h2><span>按支付时间统计</span></div>
        <div class="summary-grid">
          <ElCard shadow="never"><div class="metric-label">成交金额</div><strong>¥{{ money(report.today_amount) }}</strong><small>包含支付手续费</small></ElCard>
          <ElCard shadow="never"><div class="metric-label">成交订单</div><strong>{{ report.today_order }}</strong><small>已支付、已发货及待确认退款</small></ElCard>
          <ElCard shadow="never"><div class="metric-label">充值实付</div><strong>¥{{ money(report.today_recharge) }}</strong><small>包含支付手续费</small></ElCard>
          <ElCard shadow="never"><div class="metric-label">新增会员</div><strong>{{ report.today_user }}</strong><small>会员总数 {{ report.total_user }}</small></ElCard>
        </div>
      </section>
      <ElCard shadow="never" class="todo-card">
        <template #header><div class="card-title"><strong>待处理</strong><span>及时跟进订单与客户需求</span></div></template>
        <div class="task-grid">
          <component :is="task.allowed ? 'button' : 'div'" v-for="task in tasks" :key="task.label" class="task-item" :type="task.allowed ? 'button' : undefined" @click="task.allowed && router.push({ path: task.path, query: { status: task.status } })">
            <span>{{ task.label }}</span><strong>{{ task.value }}</strong><small v-if="task.allowed">查看列表 →</small>
          </component>
        </div>
      </ElCard>
      <div class="report-grid">
        <ElCard shadow="never">
          <template #header><div class="chart-heading"><div class="card-title"><strong>近 7 日成交</strong><span>按支付日期及订单当前状态统计</span></div><div class="metric-switch" role="group" aria-label="趋势指标"><ElButton size="small" :type="metric === 'amount' ? 'primary' : 'default'" @click="metric = 'amount'">金额</ElButton><ElButton size="small" :type="metric === 'orders' ? 'primary' : 'default'" @click="metric = 'orders'">订单</ElButton></div></div></template>
          <EchartsUI ref="chartRef" class="trend-chart" />
          <ElTable :data="report.daily" size="small" aria-label="近7日成交明细">
            <ElTableColumn prop="day" label="日期" /><ElTableColumn prop="orders" label="订单（笔）" /><ElTableColumn label="成交金额（元）"><template #default="scope">{{ money(scope.row.amount) }}</template></ElTableColumn>
          </ElTable>
        </ElCard>
        <ElCard shadow="never">
          <template #header><div class="card-title"><strong>商品销量</strong><span>在售商品累计展示销量前 5</span></div></template>
          <ElTable :data="report.top_sales" empty-text="暂无在售商品">
            <ElTableColumn prop="name" label="商品" min-width="120" show-overflow-tooltip /><ElTableColumn prop="sales" label="销量" width="78" /><ElTableColumn prop="price" label="基础价（元）" width="110" />
          </ElTable>
          <p class="report-note">销量为商品展示值，不是扣除退款后的净销量。</p>
        </ElCard>
      </div>
      <p class="report-note">统计口径：已确认退款不计入成交，待确认退款仍计入；历史数据可能随退款变化。成交金额不代表利润。</p>
    </template>
  </div>
</template>

<style scoped>
.console-page { display: grid; gap: 18px; padding: 22px; }
.notice-heading { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 14px; }
.notice-hint { margin-left: auto; }
.notice-heading span, .notice-list time { color: var(--el-text-color-secondary); font-size: 13px; }
.notice-list { display: grid; gap: 8px; margin: 12px 0 0; padding: 0; list-style: none; }
.notice-list li { display: flex; justify-content: space-between; gap: 12px; }
.notice-list li a, .notice-list li span { overflow-wrap: anywhere; }
.notice-list li a { color: inherit; text-decoration: none; }
.notice-list li a:hover { color: var(--el-color-primary); text-decoration: underline; }
.notice-list time { flex: none; }
.console-heading, .section-heading, .chart-heading { display: flex; justify-content: space-between; align-items: center; gap: 16px; }
.console-heading h1 { margin: 0; font-size: 22px; font-weight: 600; }
.console-heading p, .section-heading span, .card-title span, .report-note { margin: 6px 0 0; color: var(--el-text-color-secondary); font-size: 13px; }
.section-heading { margin: 0 0 12px; }
.section-heading h2 { margin: 0; font-size: 16px; font-weight: 600; }
.summary-grid, .task-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.summary-grid strong { display: block; margin: 12px 0 8px; font-size: 25px; font-weight: 600; line-height: 1.2; }
.summary-grid small, .metric-label { color: var(--el-text-color-secondary); }
.card-title { display: flex; flex-direction: column; }
.task-item { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; padding: 14px; border: 1px solid var(--el-border-color-lighter); border-radius: 6px; background: var(--el-fill-color-blank); color: var(--el-text-color-regular); text-align: left; }
button.task-item { cursor: pointer; }
button.task-item:hover { border-color: var(--el-color-primary); }
.task-item strong { color: var(--el-text-color-primary); font-size: 22px; }
.task-item small { color: var(--el-color-primary); }
.report-grid { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 16px; }
.trend-chart { width: 100%; height: 230px; }
.metric-switch { white-space: nowrap; }
@media (max-width: 1000px) { .summary-grid, .task-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .report-grid { grid-template-columns: 1fr; } }
@media (max-width: 520px) { .console-page { padding: 14px; } .chart-heading { align-items: flex-start; flex-direction: column; } .summary-grid, .task-grid { gap: 10px; } }
</style>
