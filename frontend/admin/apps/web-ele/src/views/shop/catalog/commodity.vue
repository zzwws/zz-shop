<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { useAccessStore } from '@vben/stores';
import { useClipboard } from '@vueuse/core';
import {
  ElAlert, ElButton, ElDatePicker, ElDialog, ElForm, ElFormItem, ElImage, ElInput, ElInputNumber,
  ElLoading, ElMessage, ElMessageBox, ElOption, ElPagination, ElRadioButton, ElRadioGroup,
  ElSelect, ElSwitch, ElTable, ElTableColumn, ElTag,
} from 'element-plus';
import { fetchCatalogDetail, fetchCatalogList, fetchCatalogOptions, submitCatalogAction } from '#/api/shop-catalog';
import RichTextEditor from '#/views/shop/components/rich-text-editor.vue';
import UploadField from '#/views/system/management/upload-field.vue';

const access = useAccessStore();
const { copy } = useClipboard({ legacy: true });
const salesPeriods = [
  { key: 'today', label: '今日' }, { key: 'yesterday', label: '昨日' },
  { key: 'week', label: '本周' }, { key: 'all', label: '累计' },
] as const;
const categories = ref<Record<string, any>[]>([]);
const purchaseFieldsEnabled = ref(false);
const purchaseFieldsChanged = ref(false);
/** 购买字段类型与后台下拉展示；提交前会把 select 的 options_text 解析成选项数组。 */
const purchaseFieldTypes = [
  { value: 'text', label: '单行文本' },
  { value: 'textarea', label: '多行文本' },
  { value: 'select', label: '下拉选项' },
  { value: 'number', label: '数字' },
];
const rows = ref<Record<string, any>[]>([]);
const vLoading = ElLoading.directive;
const emptySearch = { name: '', category_id: '', status: '', delivery_way: '', recommend: '' };
const search = reactive({ ...emptySearch });
const applied = ref({ ...emptySearch });
const loading = ref(false);
let listRequestId = 0;

const batchFields = [
  { key: 'password_status', label: '自设查询密码' },
  { key: 'coupon', label: '允许优惠券' },
  { key: 'inventory_hidden', label: '隐藏库存' },
  { key: 'recommend', label: '推荐商品' },
] as const;
type SwitchKey = (typeof batchFields)[number]['key'];
type BatchResult = { selected_count: number; updated_count: number };
const selected = ref<Record<string, any>[]>([]);
const batchTargets = ref<Record<string, any>[]>([]);
const batchForm = reactive<Partial<Record<SwitchKey, 'keep' | 0 | 1>>>({});
const batchDialog = ref(false);
const batchBusy = ref(false);
const changedFields = computed(() => batchFields.filter(({ key }) => batchForm[key] === 0 || batchForm[key] === 1));
const page = ref(1), limit = ref(20), total = ref(0);
const dialog = ref(false), editing = ref(false), saving = ref(false);
const busy = computed(() => loading.value || batchBusy.value || saving.value);
const form = reactive<Record<string, any>>({});
const skuDialog = ref(false), skuFormDialog = ref(false);
const skuProduct = ref<Record<string, any>>({});
const skus = ref<Record<string, any>[]>([]);
const legacyCount = ref(0);
const skuForm = reactive<Record<string, any>>({});

/** 节点比较与后台权限归一化规则一致。 */
function can(action: string) {
  const node = `shop.commodity/${action}`.replaceAll('_', '').toLowerCase();
  return (access.accessCodes ?? []).some((code) => code.replaceAll('_', '').toLowerCase() === node);
}

/** 只保留当前页的勾选；筛选后最后一页被移空时，回到仍有商品的末页。 */
async function load(): Promise<void> {
  const requestId = ++listRequestId;
  loading.value = true;
  selected.value = [];
  try {
    const result = await fetchCatalogList('commodity', { page: page.value, limit: limit.value, search: applied.value });
    if (requestId !== listRequestId) return;
    total.value = Number(result.total);
    purchaseFieldsEnabled.value = Boolean(result.purchase_fields_enabled);
    const lastPage = Math.max(1, Math.ceil(total.value / limit.value));
    if (page.value > lastPage) {
      page.value = lastPage;
      await load();
      return;
    }
    rows.value = result.items;
  } catch {
    // 请求拦截器负责提示，列表不保留上一次筛选的可操作商品。
    if (requestId === listRequestId) {
      rows.value = [];
      total.value = 0;
    }
  } finally {
    if (requestId === listRequestId) loading.value = false;
  }
}

/** 未点搜索的输入不参与翻页或批量操作后的刷新。 */
function query(reset = false) {
  if (busy.value) return;
  if (reset) Object.assign(search, emptySearch);
  applied.value = { ...search };
  page.value = 1;
  void load();
}

/** 修改每页条数时从第一页开始，避免沿用旧页码的选择。 */
function changePage(nextPage: number, nextLimit: number) {
  if (busy.value) return;
  page.value = nextLimit === limit.value ? nextPage : 1;
  limit.value = nextLimit;
  void load();
}

/** 每次打开都重新选择变更项，不能沿用上一次的开关值。 */
function openBatch() {
  if (busy.value || !selected.value.length) return;
  batchTargets.value = [...selected.value];
  for (const field of batchFields) batchForm[field.key] = 'keep';
  batchDialog.value = true;
}

/** 按打开弹窗时的选中行统计，让管理员看出各商品是否使用了不同的开关值。 */
function enabledCount(key: SwitchKey) {
  return batchTargets.value.filter((row) => Number(row[key]) === 1).length;
}

/** 上下架走状态权限，其他开关走编辑权限；确认文案和请求使用同一份快照。 */
async function submitBatch(status?: 0 | 1) {
  if (busy.value) return;
  const targets = status === undefined ? batchTargets.value : selected.value;
  const ids = targets.map((row) => Number(row.id));
  if (!ids.length) return;
  const fields = changedFields.value;
  if (status === undefined && !fields.length) {
    ElMessage.warning('请至少选择一项需要修改的设置');
    return;
  }
  const changes = Object.fromEntries(fields.map(({ key }) => [key, batchForm[key]]));
  const verb = status === undefined ? '修改' : (status ? '上架' : '下架');
  const names = targets.slice(0, 3).map((row) => `「${row.name}」`).join('、');
  const scope = `${names}${ids.length > 3 ? '等' : ''}共 ${ids.length} 个商品`;
  const summary = status === undefined
    ? `仅变更：${fields.map(({ key, label }) => `${label} → ${changes[key] ? '开启' : '关闭'}`).join('；')}。其他设置保持不变。`
    : '';
  batchBusy.value = true;
  try {
    await ElMessageBox.confirm(`确认${verb}${scope}？${summary}`, `批量${verb}`, {
      type: 'warning', confirmButtonText: `确认${verb}`, cancelButtonText: '取消',
    });
  } catch {
    batchBusy.value = false;
    return;
  }
  try {
    const result = status === undefined
      ? await submitCatalogAction<BatchResult>('commodity', 'edit', { id: ids, changes })
      : await submitCatalogAction<BatchResult>('commodity', 'status', { id: ids, status });
    batchDialog.value = false;
    ElMessage.success(result.updated_count
      ? `已选 ${result.selected_count} 个商品，实际${verb} ${result.updated_count} 个`
      : '所选商品已是目标设置，无需修改');
    await load();
  } finally {
    batchBusy.value = false;
  }
}

/** 后台分享是公开商品直达链接，不绑定管理员，也不承诺产生推广佣金。 */
async function copyProductLink(row: Record<string, any>) {
  try {
    await copy(String(row.share_url));
    ElMessage.success('商品链接已复制（不含推广邀请码）');
  } catch {
    await ElMessageBox.alert(String(row.share_url), '请手动复制商品链接');
  }
}

/** 读取完整商品资料后编辑，防止遗漏字段被后端默认值覆盖。 */
async function open(row?: Record<string, any>) {
  editing.value = !!row;
  const data = row ? (await fetchCatalogDetail('commodity', Number(row.id))).row : {
    category_id: 0, name: '', description: '', cover: '', tags_text: '', factory_price: 0, price: 0, user_price: 0,
    level_price_text: '', level_disable: 0, wholesale_text: '', stock: 0, inventory_hidden: 0, delivery_way: 0,
    delivery_auto_mode: 0, delivery_message: '', delivery_auto: 0, contact_type: 0, password_status: 0, coupon: 1,
    draft_status: 0, draft_premium: 0, only_user: 0, purchase_count: 0, minimum: 1, maximum: 0,
    seckill_status: 0, seckill_start_time: '', seckill_end_time: '', seckill_price: 0, send_email: 0, recommend: 0, sort: 0, status: 1,
  };
  for (const key of Object.keys(form)) delete form[key];
  Object.assign(form, data, {
    seckill_start_time: data.seckill_start_text || '', seckill_end_time: data.seckill_end_text || '',
    purchase_fields: (data.purchase_fields || []).map((field: Record<string, any>) => ({
      id: field.id,
      label: field.label || '',
      required: Number(field.required) === 1 ? 1 : 0,
      type: field.type || 'text',
      placeholder: field.placeholder || '',
      options: Array.isArray(field.options) ? field.options : [],
      options_text: Array.isArray(field.options) ? field.options.join('\n') : '',
    })),
  });
  purchaseFieldsChanged.value = false;
  dialog.value = true;
}

/** 新字段生成稳定编号，修改显示名称不会改变提交键。 */
function addPurchaseField() {
  if (form.purchase_fields.length >= 10) return;
  const id = `f${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 10)}`;
  form.purchase_fields.push({ id, label: '', required: 1, type: 'text', placeholder: '', options: [], options_text: '' });
  purchaseFieldsChanged.value = true;
}

/** 切换字段类型时同步可编辑项：下拉字段才使用选项行文本。 */
function changePurchaseFieldType(field: Record<string, any>) {
  if (field.type === 'select' && !field.options_text) field.options_text = '';
  purchaseFieldsChanged.value = true;
}

/** 把下拉选项的多行文本解析成去重后的选项数组（保存前由服务端再严格校验）。 */
function parsePurchaseFieldOptions(text: string) {
  return String(text || '').split('\n').map((line) => line.trim()).filter((line) => line !== '');
}

/** 商品描述编辑器实例：用编辑器的文档结构判断“只有空段落”的内容。 */
const descriptionEditor = ref<InstanceType<typeof RichTextEditor> | null>(null);

/** 服务端校验发货方式、秒杀时间和规格约束。 */
async function save() {
  // 封面必选（服务端同样校验），先在本端提示避免整表提交后才报错
  if (!form.cover) {
    ElMessage.warning('请上传商品封面');
    return;
  }
  saving.value = true;
  try {
    const { purchase_fields_enabled, purchase_fields, ...data } = form;
    // 编辑器判定为空（只有空段落/空列表）时按清空描述提交，不把 <p></p> 当作有效描述
    if (descriptionEditor.value?.isEmpty) data.description = '';
    const payload = purchaseFieldsChanged.value
      ? {
          ...data,
          purchase_fields: purchase_fields.map((field: Record<string, any>) => ({
            id: field.id,
            label: field.label,
            required: field.required,
            type: field.type,
            placeholder: field.type === 'number' ? '' : field.placeholder || '',
            options: field.type === 'select' ? parsePurchaseFieldOptions(field.options_text) : [],
          })),
        }
      : data;
    await submitCatalogAction('commodity', editing.value ? 'edit' : 'add', payload);
    dialog.value = false;
    ElMessage.success('保存成功');
    await load();
  } finally { saving.value = false; }
}

/** 单行和批量修改不交错，失败时也同步服务器状态。 */
async function update(row: Record<string, any>, action: 'sort' | 'status', value: number) {
  if (busy.value) return;
  saving.value = true;
  try {
    await submitCatalogAction('commodity', action, { id: row.id, [action === 'sort' ? 'value' : 'status']: value });
  } finally {
    saving.value = false;
    await load();
  }
}

/** 删除前提示，卡密和规格约束由服务器复核。 */
async function remove(row: Record<string, any>) {
  try { await ElMessageBox.confirm('确认删除此商品？', '删除商品', { type: 'warning' }); } catch { return; }
  await submitCatalogAction('commodity', 'del', { id: [row.id] });
  await load();
}

/** 规格统一走 sku 节点，旧卡池数量单独提示。 */
async function loadSkus() {
  const result = await submitCatalogAction<{ skus: Record<string, any>[]; legacy_card_count: number }>('commodity', 'sku', { type: 'list', commodity_id: skuProduct.value.id });
  skus.value = result.skus;
  legacyCount.value = result.legacy_card_count;
}

/** 打开指定商品的规格管理。 */
async function openSkus(row: Record<string, any>) {
  skuProduct.value = row;
  await loadSkus();
  skuDialog.value = true;
}

/** 规格编辑使用独立表单，避免直接修改列表快照。 */
function openSkuForm(row?: Record<string, any>) {
  for (const key of Object.keys(skuForm)) delete skuForm[key];
  Object.assign(skuForm, row || { name: '', price: '-1', sort: 0, status: 1 });
  skuFormDialog.value = true;
}

/** 新增或修改规格后刷新列表。 */
async function saveSku() {
  saving.value = true;
  try {
    await submitCatalogAction('commodity', 'sku', { ...skuForm, type: skuForm.id ? 'edit' : 'add', commodity_id: skuProduct.value.id });
    skuFormDialog.value = false;
    await loadSkus();
    await load();
  } finally { saving.value = false; }
}

/** 停用规格不会删除历史订单关联，也不会回退旧卡池。 */
async function changeSkuStatus(row: Record<string, any>, value: boolean) {
  await submitCatalogAction('commodity', 'sku', { type: 'status', commodity_id: skuProduct.value.id, id: row.id, status: value ? 1 : 0 });
  await loadSkus();
  await load();
}
onMounted(async () => {
  await load();
  categories.value = await fetchCatalogOptions('commodity');
});
</script>

<template>
  <Page title="商品管理"><div class="rounded bg-background p-4">
    <el-form inline @submit.prevent="query()">
      <el-form-item label="名称"><el-input v-model="search.name" clearable style="width: 160px" /></el-form-item>
      <el-form-item label="分类">
        <el-select v-model="search.category_id" filterable clearable style="width: 150px" placeholder="全部分类">
          <el-option v-for="category in categories" :key="category.id" :label="`${category.name}（${category.id}）`" :value="String(category.id)" />
        </el-select>
      </el-form-item>
      <el-form-item label="状态"><el-select v-model="search.status" clearable style="width: 110px"><el-option label="上架" value="1" /><el-option label="下架" value="0" /></el-select></el-form-item>
      <el-form-item label="发货"><el-select v-model="search.delivery_way" clearable style="width: 110px"><el-option label="自动" value="1" /><el-option label="手动" value="2" /></el-select></el-form-item>
      <el-form-item label="推荐"><el-select v-model="search.recommend" clearable style="width: 110px"><el-option label="已推荐" value="1" /><el-option label="未推荐" value="0" /></el-select></el-form-item>
      <el-form-item>
        <el-button native-type="submit" type="primary" :disabled="busy">搜索</el-button>
        <el-button :disabled="busy" @click="query(true)">重置</el-button>
      </el-form-item>
    </el-form>
    <div class="mb-3 flex flex-wrap items-center gap-2">
      <el-button v-if="can('add')" type="primary" :disabled="busy" @click="open()">新增商品</el-button>
      <template v-if="can('status')">
        <el-button type="success" plain :disabled="busy || !selected.length" @click="submitBatch(1)">批量上架</el-button>
        <el-button type="warning" plain :disabled="busy || !selected.length" @click="submitBatch(0)">批量下架</el-button>
      </template>
      <el-button v-if="can('edit')" type="primary" plain :disabled="busy || !selected.length" @click="openBatch">批量修改</el-button>
      <span v-if="selected.length" class="text-sm text-muted-foreground">本页已选 {{ selected.length }} 个商品</span>
    </div>
    <p class="mb-3 text-xs text-muted-foreground">成交统计按支付时间和订单当前状态计算：含待确认退款，不含已退款；金额为优惠后商品金额，不含支付手续费。历史统计会随退款状态变化。</p>
    <el-table v-loading="loading" :data="rows" row-key="id" @selection-change="selected = $event">
      <el-table-column v-if="can('edit') || can('status')" type="selection" width="45" />
      <el-table-column prop="id" label="ID" width="70" />
      <el-table-column label="封面" width="72">
        <template #default="{ row }">
          <el-image
            v-if="row.cover_url"
            :preview-src-list="[row.cover_url]"
            :src="row.cover_url"
            class="h-10 w-10 rounded-sm"
            fit="cover"
            preview-teleported
          />
          <span v-else class="text-xs text-muted-foreground">无</span>
        </template>
      </el-table-column>
      <el-table-column label="商品" min-width="190">
        <template #default="{ row }">
          {{ row.name }}
          <el-tag v-if="Number(row.recommend)" size="small" class="ml-1">推荐</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="category_name" label="分类" min-width="100" show-overflow-tooltip />
      <el-table-column prop="price" label="售价" width="90" />
      <el-table-column prop="user_price" label="会员价" width="90" />
      <el-table-column prop="stock_display" label="可售库存" width="90" />
      <el-table-column prop="card_count" label="未售卡密" width="90" />
      <el-table-column v-for="period in salesPeriods" :key="period.key" :label="`${period.label}成交`" min-width="120">
        <template #default="{ row }">
          <div>{{ row.sales_stats[period.key].quantity }} 件</div>
          <span class="text-xs text-muted-foreground">¥{{ row.sales_stats[period.key].amount }}</span>
        </template>
      </el-table-column>
      <el-table-column label="商品链接" width="85">
        <template #default="{ row }"><el-button link type="primary" :disabled="busy" @click="copyProductLink(row)">复制</el-button></template>
      </el-table-column>
      <el-table-column label="排序" width="180">
        <template #default="{ row }"><el-input-number :model-value="Number(row.sort)" :disabled="busy || !can('sort')" controls-position="right" @change="(value: number | undefined) => update(row, 'sort', value ?? 0)" /></template>
      </el-table-column>
      <el-table-column label="状态" width="85">
        <template #default="{ row }"><el-switch :model-value="Number(row.status) === 1" :disabled="busy || !can('status')" @change="(value: boolean | string | number) => update(row, 'status', value ? 1 : 0)" /></template>
      </el-table-column>
      <el-table-column label="操作" width="155" fixed="right">
        <template #default="{ row }">
          <el-button v-if="can('edit')" link type="primary" :disabled="busy" @click="open(row)">编辑</el-button>
          <el-button v-if="can('sku') && Number(row.delivery_way) === 0" link type="primary" :disabled="busy" @click="openSkus(row)">规格</el-button>
          <el-button v-if="can('del')" link type="danger" :disabled="busy" @click="remove(row)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>
    <el-pagination :current-page="page" :page-size="limit" :page-sizes="[10, 20, 50, 100]" :disabled="busy"
      class="mt-4 flex-wrap" layout="total, prev, pager, next, sizes" :total="total"
      @current-change="changePage($event, limit)" @size-change="changePage(1, $event)" />
  </div>
  <el-dialog v-model="batchDialog" title="批量修改商品" width="min(520px, 94vw)" append-to-body
    :close-on-click-modal="false" :close-on-press-escape="!batchBusy" :show-close="!batchBusy">
    <p class="mb-4 text-sm text-muted-foreground">已选 {{ batchTargets.length }} 个商品。保持原设置时，各商品沿用自己的开关值。</p>
    <el-form label-position="top" :disabled="batchBusy">
      <el-form-item v-for="field in batchFields" :key="field.key" :label="field.label">
        <el-radio-group v-model="batchForm[field.key]" :aria-label="field.label">
          <el-radio-button value="keep">保持原设置</el-radio-button>
          <el-radio-button :value="1">开启</el-radio-button>
          <el-radio-button :value="0">关闭</el-radio-button>
        </el-radio-group>
        <span class="ml-2 text-xs text-muted-foreground">已开启 {{ enabledCount(field.key) }} / {{ batchTargets.length }}</span>
        <div v-if="field.key === 'password_status'" class="w-full text-xs leading-5 text-muted-foreground">开启后买家下单需自设查询密码并凭密码查单；关闭后买家凭联系方式查单，已有订单不受影响。</div>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button :disabled="batchBusy" @click="batchDialog = false">取消</el-button>
      <el-button type="primary" :loading="batchBusy" :disabled="!changedFields.length" @click="submitBatch()">核对修改</el-button>
    </template>
  </el-dialog>
  <el-dialog v-model="dialog" :title="editing ? '编辑商品' : '新增商品'" width="min(800px, 95vw)" append-to-body><el-form label-width="130px" class="max-h-[65vh] overflow-auto">
    <el-form-item label="商品封面" required><UploadField v-model="form.cover" folder="commodity" /></el-form-item><el-form-item label="商品分类" required><el-select v-model="form.category_id" filterable placeholder="选择分类"><el-option v-for="category in categories" :key="category.id" :label="category.name" :value="Number(category.id)" /></el-select></el-form-item><el-form-item label="名称" required><el-input v-model="form.name" maxlength="120" /></el-form-item><el-form-item label="商品描述"><RichTextEditor ref="descriptionEditor" v-model="form.description" /></el-form-item><el-form-item label="标签"><el-input v-model="form.tags_text" type="textarea" placeholder="每行文字|#颜色" /></el-form-item>
    <el-form-item v-for="field in [{ key: 'factory_price', label: '成本价' }, { key: 'price', label: '售价' }, { key: 'user_price', label: '会员价' }, { key: 'draft_premium', label: '预选加价' }, { key: 'seckill_price', label: '秒杀价' }]" :key="field.key" :label="field.label"><el-input v-model="form[field.key]" /></el-form-item>
    <el-form-item label="等级价格"><el-input v-model="form.level_price_text" type="textarea" placeholder="每行 等级ID:价格" /></el-form-item><el-form-item label="批发价格"><el-input v-model="form.wholesale_text" type="textarea" placeholder="每行 数量:价格" /></el-form-item>
    <el-form-item label="发货方式"><el-select v-model="form.delivery_way" :disabled="!!form.has_sku"><el-option label="自动发货" :value="0" /><el-option label="手动发货" :value="1" /></el-select></el-form-item><el-form-item label="发卡顺序"><el-select v-model="form.delivery_auto_mode"><el-option label="旧卡先发" :value="0" /><el-option label="随机发卡" :value="1" /><el-option label="新卡先发" :value="2" /></el-select></el-form-item><el-form-item label="发货内容"><el-input v-model="form.delivery_message" type="textarea" /></el-form-item>
    <el-form-item label="联系方式类型"><el-select v-model="form.contact_type"><el-option label="任意" :value="0" /><el-option label="手机号" :value="1" /><el-option label="邮箱" :value="2" /><el-option label="QQ" :value="3" /></el-select></el-form-item>
    <el-form-item v-for="field in [{ key: 'stock', label: '手动库存（0不限）' }, { key: 'purchase_count', label: '限购次数' }, { key: 'minimum', label: '最少购买' }, { key: 'maximum', label: '最多购买（0不限）' }, { key: 'sort', label: '排序' }]" :key="field.key" :label="field.label"><el-input-number v-model="form[field.key]" /></el-form-item>
    <el-form-item v-for="field in [{ key: 'level_disable', label: '禁用等级折扣' }, { key: 'inventory_hidden', label: '隐藏库存' }, { key: 'delivery_auto', label: '付款即发货' }, { key: 'password_status', label: '查询密码' }, { key: 'coupon', label: '允许优惠券' }, { key: 'draft_status', label: '卡密预选' }, { key: 'only_user', label: '仅会员购买' }, { key: 'seckill_status', label: '启用秒杀' }, { key: 'send_email', label: '发送邮件' }, { key: 'recommend', label: '推荐' }, { key: 'status', label: '上架' }]" :key="field.key" :label="field.label"><el-switch v-model="form[field.key]" :active-value="1" :inactive-value="0" /></el-form-item>
    <el-form-item label="购买字段">
      <div class="w-full">
        <p v-if="!purchaseFieldsEnabled" class="mb-2 text-xs text-muted-foreground">购买字段未开放，请先在“店铺配置 → 注册与交易”中开启“商品购买字段”；已有字段仍会在下单时校验。</p>
        <div v-for="(field, index) in form.purchase_fields" :key="field.id" class="mb-3 rounded border border-border p-3">
          <div class="flex flex-wrap items-center gap-2">
            <el-input v-model="field.label" placeholder="字段名称，如游戏区服" maxlength="40" style="width: 210px" :disabled="!purchaseFieldsEnabled" @input="purchaseFieldsChanged = true" />
            <el-select v-model="field.type" style="width: 120px" :disabled="!purchaseFieldsEnabled" @change="changePurchaseFieldType(field)">
              <el-option v-for="option in purchaseFieldTypes" :key="option.value" :label="option.label" :value="option.value" />
            </el-select>
            <span class="text-sm">必填</span><el-switch v-model="field.required" :active-value="1" :inactive-value="0" :disabled="!purchaseFieldsEnabled" @change="purchaseFieldsChanged = true" />
            <el-button link type="danger" :disabled="!purchaseFieldsEnabled" @click="form.purchase_fields.splice(index, 1); purchaseFieldsChanged = true">移除</el-button>
          </div>
          <div v-if="field.type === 'select'" class="mt-2">
            <div class="mb-1 text-xs text-muted-foreground">下拉选项（每行一个，2-20项，每项不超过60字）</div>
            <el-input v-model="field.options_text" type="textarea" :rows="3" placeholder="每行一个选项，例如：&#10;一区&#10;二区" :disabled="!purchaseFieldsEnabled" @input="purchaseFieldsChanged = true" />
          </div>
          <div v-else-if="field.type !== 'number'" class="mt-2">
            <el-input v-model="field.placeholder" placeholder="填写提示（选填，最多60字）" maxlength="60" :disabled="!purchaseFieldsEnabled" @input="purchaseFieldsChanged = true" />
          </div>
        </div>
        <el-button :disabled="!purchaseFieldsEnabled || form.purchase_fields.length >= 10" @click="addPurchaseField">添加字段</el-button>
        <p class="mt-1 text-xs text-muted-foreground">最多10项，每项最多500字；请勿要求买家填写密码、验证码或其他敏感凭据。</p>
      </div>
    </el-form-item>
    <el-form-item label="秒杀开始"><el-date-picker v-model="form.seckill_start_time" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" /></el-form-item><el-form-item label="秒杀结束"><el-date-picker v-model="form.seckill_end_time" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" /></el-form-item>
  </el-form><template #footer><el-button @click="dialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="save">保存</el-button></template></el-dialog>
  <el-dialog v-model="skuDialog" :title="`规格管理 - ${skuProduct.name || ''}`" width="700px" append-to-body><el-alert :title="`旧卡池 ${legacyCount} 张；规格模式下旧卡不参与新订单。规格不支持删除。`" type="warning" :closable="false" /><el-button class="my-3" type="primary" @click="openSkuForm()">新增规格</el-button><el-table :data="skus"><el-table-column prop="id" label="ID" width="70" /><el-table-column prop="name" label="名称" /><el-table-column prop="price" label="价格（-1跟随商品）" /><el-table-column prop="card_count" label="未售卡密" /><el-table-column prop="sort" label="排序" /><el-table-column label="启用"><template #default="{ row }"><el-switch :model-value="Number(row.status) === 1" @change="(value: boolean | string | number) => changeSkuStatus(row, Boolean(value))" /></template></el-table-column><el-table-column label="操作" width="80"><template #default="{ row }"><el-button link type="primary" @click="openSkuForm(row)">编辑</el-button></template></el-table-column></el-table></el-dialog>
  <el-dialog v-model="skuFormDialog" title="规格信息" width="450px" append-to-body><el-form label-width="100px"><el-form-item label="名称"><el-input v-model="skuForm.name" maxlength="64" /></el-form-item><el-form-item label="价格"><el-input v-model="skuForm.price" placeholder="-1 跟随商品" /></el-form-item><el-form-item label="排序"><el-input-number v-model="skuForm.sort" /></el-form-item><el-form-item label="启用"><el-switch v-model="skuForm.status" :active-value="1" :inactive-value="0" /></el-form-item></el-form><template #footer><el-button @click="skuFormDialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="saveSku">保存</el-button></template></el-dialog>
  </Page>
</template>
