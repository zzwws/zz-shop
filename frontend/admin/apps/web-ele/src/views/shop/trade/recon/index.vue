<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElMessage, ElMessageBox, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchReconList, submitReconAction } from '#/api/shop-trade';
import { hasNode } from '#/views/system/management/modules';

/** 迟到支付与佣金冲销共用的对账页，由 resource 决定列、状态与可执行动作。 */
const props = defineProps<{ resource: 'commissionreversal' | 'latepay' }>();

const titles = { latepay: '迟到支付对账', commissionreversal: '佣金冲销' } as const;
const statusTexts: Record<string, Record<string, string>> = {
  latepay: { '0': '待处理', '1': '已原路退款', '2': '已核销' },
  commissionreversal: { '0': '待追偿', '1': '已冲销', '2': '人工核销' },
};
const statusTypes: Record<string, Record<string, 'danger' | 'info' | 'success' | 'warning'>> = {
  latepay: { '0': 'warning', '1': 'success', '2': 'info' },
  commissionreversal: { '0': 'danger', '1': 'success', '2': 'info' },
};

/** 状态文案与标签类型统一在此取默认值，模板里不再对字典做二次判空。 */
function statusTextOf(value: unknown): string {
  return statusTexts[props.resource]?.[String(value)] ?? String(value ?? '');
}

function statusTypeOf(value: unknown): 'danger' | 'info' | 'success' | 'warning' {
  return statusTypes[props.resource]?.[String(value)] ?? 'info';
}
// 迟到支付写明原订单状态，便于运营判断该笔款项为何不应发货。
const orderStatusText: Record<string, string> = { '1': '已支付', '2': '已发货', '3': '已关闭', '4': '待确认退款', '5': '已退款' };
const sourceText: Record<string, string> = { '0': '余额退款时冲销', '1': '平台退款确认时冲销' };

const rows = ref<any[]>([]);
const total = ref(0);
const page = ref(1);
const limit = ref(20);
const loading = ref(false);
const busy = ref(false);
const search = reactive<Record<string, any>>({ status: '' });
const dialogVisible = ref(false);
const dialogMode = ref<'confirm' | 'writeoff' | 'reversal-writeoff'>('confirm');
const current = ref<any>({});
const form = reactive<Record<string, any>>({ refund_no: '', amount: '', note: '' });

/** 权限节点与控制器方法同名小写，避免前端可见但服务端拒绝。 */
function can(action: string) {
  return hasNode(`shop.order/${action}`);
}

/** 秒级 bigint 转本地时间；0 或空表示未发生。 */
function formatUnixSeconds(value: unknown): string {
  const seconds = Math.floor(Number(value) || 0);
  if (seconds <= 0) return '-';
  const date = new Date(seconds * 1000);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

/** 查询当前页；连续点击时只采用最后一次请求结果。 */
let latestQuery = 0;
async function query(reset = false) {
  if (reset) page.value = 1;
  const queryId = ++latestQuery;
  loading.value = true;
  try {
    const result = await fetchReconList(props.resource, { page: page.value, limit: limit.value, search: { ...search } });
    if (queryId === latestQuery) {
      rows.value = result.items;
      total.value = Number(result.total);
    }
  } finally {
    if (queryId === latestQuery) loading.value = false;
  }
}

/** 打开处理弹窗；退款金额默认填到账金额，仍需管理员与平台账单核对。 */
function openWriteOff(row: any, mode: 'confirm' | 'writeoff' | 'reversal-writeoff') {
  current.value = row;
  dialogMode.value = mode;
  Object.keys(form).forEach((key) => delete form[key]);
  Object.assign(form, { refund_no: '', amount: String(row.notify_amount ?? ''), note: '' });
  dialogVisible.value = true;
}

/** 提交前要求明确确认，资金类操作不做静默处理。 */
async function submit() {
  if (busy.value) return;
  const prompts = {
    confirm: '确认已在支付平台原路退款，且金额与流水号均核对无误？',
    writeoff: '确认该笔到账无需退款？该操作只记录核销说明，不会退回资金。',
    'reversal-writeoff': '确认无法追回该笔佣金并做人工核销？核销后不再自动扣款。',
  } as const;
  try {
    await ElMessageBox.confirm(prompts[dialogMode.value], '请确认', { type: 'warning' });
  } catch {
    return;
  }
  busy.value = true;
  try {
    const action = props.resource === 'latepay'
      ? (dialogMode.value === 'confirm' ? 'latepayconfirm' : 'latepaywriteoff')
      : 'commissionreversalwriteoff';
    const data = dialogMode.value === 'confirm'
      ? { id: current.value.id, refund_no: form.refund_no, amount: form.amount }
      : { id: current.value.id, note: form.note };
    await submitReconAction(action, data);
    ElMessage.success('操作成功');
    dialogVisible.value = false;
    await query();
  } finally {
    busy.value = false;
  }
}

/** 余额补足后重试扣回佣金，不弹输入框。 */
async function retryReversal(row: any) {
  try {
    await ElMessageBox.confirm('确认重新尝试从推广人余额扣回这笔佣金？', '请确认', { type: 'warning' });
  } catch {
    return;
  }
  busy.value = true;
  try {
    await submitReconAction('commissionreversalretry', { id: row.id });
    ElMessage.success('已重新执行冲销');
    await query();
  } finally {
    busy.value = false;
  }
}

onMounted(() => query());
</script>

<template>
  <Page :title="titles[resource]">
    <div class="rounded bg-white p-4 dark:bg-neutral-900">
      <el-alert
        v-if="resource === 'latepay'"
        class="mb-3"
        type="warning"
        :closable="false"
        title="这些订单在关闭或退款后仍收到成功支付，系统不会重新发货，也不会重新占用库存。请在支付平台按原渠道原路退款，再登记平台退款流水；确属无需退款的必须填写核销说明。"
      />
      <el-alert
        v-else
        class="mb-3"
        type="info"
        :closable="false"
        title="订单实退完成时按原佣金流水与金额冲销。推广人余额不足时不扣成负数，也不回滚已发生的外部退款，而是挂账等待余额补足后重试或人工核销。"
      />
      <el-form inline @submit.prevent="query(true)">
        <el-form-item label="订单号"><el-input v-model="search.trade_no" clearable /></el-form-item>
        <el-form-item v-if="resource === 'latepay'" label="平台支付流水"><el-input v-model="search.pay_trade_no" clearable /></el-form-item>
        <el-form-item v-else label="推广人ID"><el-input v-model="search.parent_id" clearable /></el-form-item>
        <el-form-item label="状态">
          <el-select v-model="search.status" clearable style="width: 150px">
            <el-option v-for="(label, value) in statusTexts[resource]" :key="value" :label="label" :value="value" />
          </el-select>
        </el-form-item>
        <el-form-item><el-button type="primary" native-type="submit">查询</el-button></el-form-item>
      </el-form>
      <el-table v-loading="loading" :data="rows" border>
        <el-table-column prop="id" label="ID" width="75" />
        <el-table-column prop="trade_no" label="订单号" min-width="180" show-overflow-tooltip />
        <template v-if="resource === 'latepay'">
          <el-table-column label="原订单状态" width="110">
            <template #default="{ row }">{{ orderStatusText[String(row.origin_status)] ?? row.origin_status }}</template>
          </el-table-column>
          <el-table-column prop="pay_name" label="支付方式" width="120" />
          <el-table-column prop="notify_amount" label="到账金额" width="110" />
          <el-table-column prop="pay_trade_no" label="平台支付流水" min-width="190" show-overflow-tooltip />
          <el-table-column label="到账时间" width="170"><template #default="{ row }">{{ formatUnixSeconds(row.notify_time) }}</template></el-table-column>
          <el-table-column prop="refund_no" label="平台退款流水" min-width="170" show-overflow-tooltip />
        </template>
        <template v-else>
          <el-table-column prop="parent_id" label="推广人ID" width="110" />
          <el-table-column prop="amount" label="应冲销金额" width="120" />
          <el-table-column label="触发点" width="160"><template #default="{ row }">{{ sourceText[String(row.source)] ?? row.source }}</template></el-table-column>
          <el-table-column label="处理时间" width="170"><template #default="{ row }">{{ formatUnixSeconds(row.handled_at) }}</template></el-table-column>
        </template>
        <el-table-column prop="note" label="说明" min-width="180" show-overflow-tooltip />
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="statusTypeOf(row.status)">{{ statusTextOf(row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" fixed="right" width="170">
          <template #default="{ row }">
            <div class="flex flex-wrap items-center gap-1.5 [&>.el-button]:!m-0 [&>.el-button]:!px-0">
              <template v-if="Number(row.status) === 0">
                <template v-if="resource === 'latepay'">
                  <el-button v-if="can('latepayconfirm')" link type="primary" :disabled="busy" @click="openWriteOff(row, 'confirm')">登记退款</el-button>
                  <el-button v-if="can('latepaywriteoff')" link type="warning" :disabled="busy" @click="openWriteOff(row, 'writeoff')">核销</el-button>
                </template>
                <template v-else>
                  <el-button v-if="can('commissionreversalretry')" link type="primary" :disabled="busy" @click="retryReversal(row)">重试冲销</el-button>
                  <el-button v-if="can('commissionreversalwriteoff')" link type="warning" :disabled="busy" @click="openWriteOff(row, 'reversal-writeoff')">人工核销</el-button>
                </template>
              </template>
              <span v-else>-</span>
            </div>
          </template>
        </el-table-column>
      </el-table>
      <el-pagination
        v-model:current-page="page"
        v-model:page-size="limit"
        class="mt-4"
        :total="total"
        :page-sizes="[20, 50, 100]"
        layout="total, sizes, prev, pager, next"
        @current-change="query()"
        @size-change="page = 1; query()"
      />
    </div>
    <el-dialog v-model="dialogVisible" :title="dialogMode === 'confirm' ? '登记平台退款' : '填写核销说明'" width="520px" destroy-on-close>
      <el-form label-width="110px">
        <template v-if="dialogMode === 'confirm'">
          <el-form-item label="到账金额"><el-input :model-value="current.notify_amount" disabled /></el-form-item>
          <el-form-item label="退款金额"><el-input v-model="form.amount" placeholder="必须与到账金额一致" /></el-form-item>
          <el-form-item label="平台退款流水"><el-input v-model="form.refund_no" maxlength="64" /></el-form-item>
        </template>
        <el-form-item v-else label="核销说明">
          <el-input v-model="form.note" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="请说明无法退款或无法追偿的原因" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="busy" @click="submit">提交</el-button>
      </template>
    </el-dialog>
  </Page>
</template>
