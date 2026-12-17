<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { useAccessStore } from '@vben/stores';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElMessageBox, ElOption, ElPagination, ElSelect, ElSwitch, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { exportCards, fetchCatalogList, fetchCatalogOptions, submitCatalogAction, uploadCardFile } from '#/api/shop-catalog';
const access = useAccessStore();
const rows = ref<Record<string, any>[]>([]);
const products = ref<Record<string, any>[]>([]);
const skuOptions = ref<Record<string, any>[]>([]);
const selected = ref<Record<string, any>[]>([]);
const search = reactive<Record<string, any>>({ commodity_id: '', sku_id: '', status: '', secret: '', note: '' });
const applied = ref<Record<string, any>>({});
const page = ref(1);
const limit = ref(20);
const total = ref(0);
const dialog = ref(false);
const action = ref('add');
const form = reactive<Record<string, any>>({});
const file = ref<File>();
const saving = ref(false);

/** 按现有节点规范判断操作权限。 */
function can(name: string) {
  const node = `shop.card/${name}`.replaceAll('_', '').toLowerCase();
  return (access.accessCodes ?? []).some((code) => code.replaceAll('_', '').toLowerCase() === node);
}

/** 搜索条件快照用于分页与导出，避免导出未应用的输入。 */
async function load(apply = false) {
  if (apply) { applied.value = { ...search }; page.value = 1; }
  const result = await fetchCatalogList('card', { page: page.value, limit: limit.value, search: applied.value });
  rows.value = result.items;
  total.value = Number(result.total);
}

/** 打开卡密操作表单，导出沿用已应用筛选。 */
async function open(name: string) {
  action.value = name;
  for (const key of Object.keys(form)) delete form[key];
  Object.assign(form, name === 'export' ? { ...applied.value, commodity_id: applied.value.commodity_id ? Number(applied.value.commodity_id) : '', sku_id: applied.value.sku_id === '' || applied.value.sku_id == null ? '' : Number(applied.value.sku_id), limit: 500, lock: 0 } : { commodity_id: '', sku_id: 0, note: '', secret: '', cards: '', unique_check: 0 });
  file.value = undefined;
  await loadSkuOptions(false);
  dialog.value = true;
}

/** 商品切换时清除旧规格；导出保留筛选快照。 */
async function loadSkuOptions(reset = true) {
  if (reset) form.sku_id = action.value === 'export' ? '' : 0;
  const productId = Number(form.commodity_id);
  skuOptions.value = [];
  if (!productId) return;
  const options = await fetchCatalogOptions('card', productId);
  if (Number(form.commodity_id) === productId) skuOptions.value = options;
}

/** 上传文件卡和文本导入分开提交，均由后端校验商品与规格归属。 */
async function save() {
  if (action.value === 'file' && !file.value) { ElMessage.warning('请选择文件'); return; }
  saving.value = true;
  try {
    if (action.value === 'file') await uploadCardFile(file.value!, form);
    else if (action.value === 'export') await exportCards(form);
    else await submitCatalogAction('card', action.value, form);
    dialog.value = false;
    ElMessage.success('操作成功');
    await load();
  } catch (error) {
    if (action.value === 'export') ElMessage.error(error instanceof Error ? error.message : '导出失败');
  } finally { saving.value = false; }
}

/** 批量操作仅提交选中行，订单占用与已售限制由服务端复核。 */
async function operate(name: 'del' | 'lock', list: Record<string, any>[], lock = 1) {
  if (!list.length) { ElMessage.warning('请先选择卡密'); return; }
  try { await ElMessageBox.confirm(`确认${name === 'del' ? '删除' : lock ? '锁定' : '解锁'} ${list.length} 条卡密？`, '确认操作', { type: 'warning' }); } catch { return; }
  await submitCatalogAction('card', name, { id: list.map((row) => row.id), lock });
  await load();
}

/** 读取浏览器选择的单个文件。 */
function chooseFile(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.[0];
}
onMounted(async () => {
  await load(true);
  products.value = await fetchCatalogOptions('card');
});
</script>

<template>
  <Page title="卡密管理"><div class="rounded bg-background p-4">
    <el-form inline @submit.prevent="load(true)">
      <el-form-item label="商品ID"><el-input v-model="search.commodity_id" clearable /></el-form-item><el-form-item label="规格ID"><el-input v-model="search.sku_id" clearable placeholder="0为无规格" /></el-form-item>
      <el-form-item label="状态"><el-select v-model="search.status" clearable style="width: 110px"><el-option label="未售" value="0" /><el-option label="已售" value="1" /><el-option label="锁定" value="2" /></el-select></el-form-item>
      <el-form-item label="卡密"><el-input v-model="search.secret" clearable /></el-form-item><el-form-item label="备注"><el-input v-model="search.note" clearable /></el-form-item><el-button native-type="submit" type="primary">搜索</el-button>
    </el-form>
    <div class="mb-3"><el-button v-if="can('add')" type="primary" @click="open('add')">新增</el-button><el-button v-if="can('import')" @click="open('import')">批量导入</el-button><el-button v-if="can('file')" @click="open('file')">导入文件卡</el-button><el-button v-if="can('export')" @click="open('export')">导出文本卡</el-button><el-button v-if="can('lock')" @click="operate('lock', selected, 1)">锁定</el-button><el-button v-if="can('lock')" @click="operate('lock', selected, 0)">解锁</el-button><el-button v-if="can('del')" type="danger" @click="operate('del', selected)">删除</el-button></div>
    <el-table :data="rows" row-key="id" @selection-change="selected = $event"><el-table-column type="selection" width="45" /><el-table-column prop="id" label="ID" width="75" /><el-table-column prop="m_name" label="商品" min-width="160" /><el-table-column prop="sku_name" label="规格" min-width="120" /><el-table-column prop="secret" label="卡密/文件名" min-width="180" show-overflow-tooltip /><el-table-column label="状态" width="90"><template #default="{ row }"><el-tag :type="(['success', 'info', 'warning'] as const)[Number(row.status)] || 'info'">{{ ['未售', '已售', '锁定'][Number(row.status)] ?? row.status }}</el-tag></template></el-table-column><el-table-column prop="trade_no" label="订单号" min-width="180" /><el-table-column prop="note" label="备注" min-width="140" /><el-table-column prop="purchase_time_text" label="售出时间" width="170" /><el-table-column prop="create_time" label="创建时间" width="170" /></el-table>
    <el-pagination v-model:current-page="page" v-model:page-size="limit" class="mt-4" layout="total, prev, pager, next, sizes" :total="total" @current-change="load()" @size-change="load()" />
  </div>
  <el-dialog v-model="dialog" :title="({ add: '新增卡密', import: '批量导入', file: '导入文件卡', export: '导出文本卡' } as Record<string, string>)[action]" width="550px" append-to-body><el-form label-width="110px">
    <el-form-item label="商品"><el-select v-model="form.commodity_id" filterable clearable placeholder="请选择商品" @change="loadSkuOptions()"><el-option v-for="product in products" :key="product.id" :label="product.name" :value="Number(product.id)" /></el-select></el-form-item><el-form-item label="规格"><el-select v-model="form.sku_id" :clearable="action === 'export'" placeholder="请选择规格"><el-option label="无规格旧卡" :value="0" /><el-option v-for="sku in skuOptions" :key="sku.id" :label="`${sku.name}${Number(sku.status) ? '' : '（停用）'}`" :value="Number(sku.id)" :disabled="action !== 'export' && Number(sku.status) !== 1" /></el-select></el-form-item>
    <template v-if="action === 'export'"><el-form-item label="状态"><el-select v-model="form.status" clearable><el-option label="未售" value="0" /><el-option label="已售" value="1" /><el-option label="锁定" value="2" /></el-select></el-form-item><el-form-item label="最多导出"><el-input-number v-model="form.limit" :min="1" :max="5000" /></el-form-item><el-form-item label="导出后锁定"><el-switch v-model="form.lock" :active-value="1" :inactive-value="0" /></el-form-item><el-alert title="仅导出文本卡，不包含文件卡；卡密内容和备注搜索不参与导出。" type="warning" :closable="false" /></template>
    <template v-else><el-form-item label="备注"><el-input v-model="form.note" maxlength="64" /></el-form-item><el-form-item v-if="action === 'add'" label="卡密"><el-input v-model="form.secret" type="textarea" /></el-form-item><template v-if="action === 'import'"><el-form-item label="卡密（每行一条）"><el-input v-model="form.cards" type="textarea" :rows="8" /></el-form-item><el-form-item label="查重"><el-switch v-model="form.unique_check" :active-value="1" :inactive-value="0" /></el-form-item></template><el-form-item v-if="action === 'file'" label="选择文件"><input type="file" @change="chooseFile" /></el-form-item></template>
  </el-form><template #footer><el-button @click="dialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="save">确定</el-button></template></el-dialog></Page>
</template>
