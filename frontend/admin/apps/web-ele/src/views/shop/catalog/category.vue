<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { useAccessStore } from '@vben/stores';
import { useClipboard } from '@vueuse/core';
import {
  ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber,
  ElMessage, ElMessageBox, ElOption, ElSelect, ElSwitch, ElTable, ElTableColumn, ElTag,
} from 'element-plus';
import { fetchCatalogDetail, fetchCatalogList, submitCatalogAction } from '#/api/shop-catalog';

type CategoryRow = Record<string, any>;
const access = useAccessStore();
const { copy } = useClipboard({ legacy: true });
const rows = ref<CategoryRow[]>([]);
const tops = ref<{ id: number; name: string }[]>([]);
const selected = ref<CategoryRow[]>([]);
const supportsHidden = ref<boolean>();
const shopUrl = ref('');
const search = reactive({ name: '', status: '', hidden: '' });
const applied = ref({ ...search });
const form = reactive<CategoryRow>({});
const dialog = ref(false);
const busy = ref(false);
const loading = ref(false);
const editing = ref(false);
const disabled = computed(() => busy.value || loading.value);
const parents = computed(() => tops.value.filter((item) => item.id !== Number(form.id)));

/** 使用现有节点控制单行与批量操作，服务端仍按相同的节点逐次校验。 */
function can(action: string) {
  const node = `shop.category/${action}`.toLowerCase().replaceAll('_', '');
  return (access.accessCodes ?? []).some((code) => code.toLowerCase().replaceAll('_', '') === node);
}

/** 仅使用已提交的筛选；换一批结果时清除勾选，防止误操作已不可见的行。 */
async function load() {
  loading.value = true;
  try {
    const result = await fetchCatalogList('category', { search: applied.value });
    rows.value = result.items;
    selected.value = [];
    tops.value = result.tops;
    supportsHidden.value = result.supports_hidden;
    shopUrl.value = result.shop_url;
  } finally {
    loading.value = false;
  }
}

/** 搜索和重置都从服务器获取完整的上级选项。 */
function query(reset = false) {
  if (disabled.value) return;
  if (reset) Object.assign(search, { name: '', status: '', hidden: '' });
  applied.value = { ...search };
  void load();
}

/** 编辑取原始数据，避免将树形缩进或继承的隐藏状态写回子级。 */
async function open(row?: CategoryRow) {
  if (disabled.value) return;
  busy.value = true;
  try {
    const data = row ? (await fetchCatalogDetail('category', Number(row.id))).row : { pid: 0, name: '', icon: '', sort: 0, status: 1 };
    editing.value = !!row;
    for (const key of Object.keys(form)) delete form[key];
    Object.assign(form, data);
    for (const key of ['pid', 'sort', 'status']) form[key] = Number(data[key]);
    if (supportsHidden.value) form.hidden = Number(data.hidden ?? 0);
    dialog.value = true;
  } finally {
    busy.value = false;
  }
}

/** 提交期间锁住表单，只有保存成功后才刷新列表。 */
async function save() {
  if (disabled.value) return;
  if (!String(form.name ?? '').trim()) { ElMessage.warning('请填写分类名称'); return; }
  busy.value = true;
  try {
    await submitCatalogAction('category', editing.value ? 'edit' : 'add', form);
    dialog.value = false;
    ElMessage.success('保存成功');
    await load();
  } finally {
    busy.value = false;
  }
}

/** 确认框展示本次实际选择的行数；快照不随列表勾选变化，未选中的下级绝不级联删除。 */
async function changeSelection(action: 'del' | 'disable' | 'enable', targets: CategoryRow[]) {
  if (disabled.value || !targets.length) return;
  const ids = targets.map((row) => Number(row.id));
  const verb = { del: '删除', disable: '停用', enable: '启用' }[action];
  const scope = targets.length === 1 ? `分类「${targets[0]?.name}」` : `所选 ${ids.length} 个分类`;
  const note = action === 'del' ? '此操作不可撤销。如有商品或未选中的下级，整批都不会删除。' : '只修改所选分类。上级停用时，其下级也不可访问。';
  try {
    await ElMessageBox.confirm(`确认${verb}${scope}？${note}`, `${verb}分类`, { type: 'warning', confirmButtonText: `确认${verb}`, cancelButtonText: '取消' });
  } catch { return; }
  busy.value = true;
  try {
    if (action === 'del') await submitCatalogAction('category', 'del', { id: ids });
    else await submitCatalogAction('category', 'status', { id: ids, status: action === 'enable' ? 1 : 0 });
    ElMessage.success(`${verb}成功`);
    await load();
  } finally {
    busy.value = false;
  }
}

/** 单行开关与排序沿用原有权限，失败时按服务端值恢复。 */
async function update(row: CategoryRow, action: 'sort' | 'status', value: number) {
  if (disabled.value) return;
  busy.value = true;
  try {
    await submitCatalogAction('category', action, { id: row.id, [action === 'sort' ? 'value' : 'status']: value });
  } finally {
    busy.value = false;
    await load();
  }
}

/** 使用商城的 hash 路由，不把后台目录或管理员凭据带进分享链接。 */
async function copyLink(row: CategoryRow) {
  const url = `${shopUrl.value}?category_id=${row.id}`;
  try {
    await copy(url);
    ElMessage.success('分类链接已复制');
  } catch {
    await ElMessageBox.alert(url, '请手动复制分类链接');
  }
}

onMounted(load);
</script>

<template>
  <Page title="商品分类">
    <div class="rounded bg-background p-4">
      <el-form inline @submit.prevent="query()">
        <el-form-item label="名称"><el-input v-model="search.name" clearable /></el-form-item>
        <el-form-item label="状态"><el-select v-model="search.status" clearable style="width: 120px"><el-option label="启用" value="1" /><el-option label="停用" value="0" /></el-select></el-form-item>
        <el-form-item v-if="supportsHidden" label="隐藏"><el-select v-model="search.hidden" clearable style="width: 120px"><el-option label="是" value="1" /><el-option label="否" value="0" /></el-select></el-form-item>
        <el-form-item>
          <el-button native-type="submit" type="primary" :loading="loading" :disabled="busy">搜索</el-button>
          <el-button :disabled="disabled" @click="query(true)">重置</el-button>
        </el-form-item>
      </el-form>
      <el-alert v-if="supportsHidden === false" class="mb-3" title="隐藏分类尚未启用，请先完成 update.sql 第 28 段升级。" type="warning" :closable="false" />
      <div class="mb-3 flex flex-wrap items-center gap-2">
        <el-button v-if="can('add')" type="primary" :disabled="disabled" @click="open()">新增分类</el-button>
        <template v-if="can('status')">
          <el-button type="success" plain :disabled="disabled || !selected.length" @click="changeSelection('enable', selected)">批量启用</el-button>
          <el-button type="warning" plain :disabled="disabled || !selected.length" @click="changeSelection('disable', selected)">批量停用</el-button>
        </template>
        <el-button v-if="can('del')" type="danger" plain :disabled="disabled || !selected.length" @click="changeSelection('del', selected)">批量删除</el-button>
        <span v-if="selected.length" class="text-sm text-muted-foreground">已选 {{ selected.length }} 个分类</span>
      </div>
      <el-table :data="rows" row-key="id" @selection-change="selected = $event">
        <el-table-column v-if="can('status') || can('del')" type="selection" width="45" />
        <el-table-column prop="id" label="ID" width="75" />
        <el-table-column label="分类名称" min-width="180" show-overflow-tooltip>
          <template #default="{ row }"><span v-if="Number(row.pid)" class="ml-4 mr-1 text-muted-foreground">└</span>{{ row.name }}</template>
        </el-table-column>
        <el-table-column prop="icon" label="图标" min-width="90" show-overflow-tooltip />
        <el-table-column label="排序" width="180"><template #default="{ row }"><el-input-number :model-value="Number(row.sort)" :disabled="disabled || !can('sort')" controls-position="right" @change="(value: number | undefined) => update(row, 'sort', value ?? 0)" /></template></el-table-column>
        <el-table-column label="状态" width="90"><template #default="{ row }"><el-switch :model-value="Number(row.status) === 1" :disabled="disabled || !can('status')" @change="(value: boolean | string | number) => update(row, 'status', value ? 1 : 0)" /></template></el-table-column>
        <el-table-column label="商城展示" width="120">
          <template #default="{ row }">
            <el-tag v-if="!row.available" type="info">{{ Number(row.status) ? '上级不可用' : '已停用' }}</el-tag>
            <el-tag v-else-if="Number(row.hidden)" type="warning">已隐藏</el-tag>
            <el-tag v-else-if="row.parent_hidden" type="warning">随上级隐藏</el-tag>
            <el-tag v-else type="success">公开</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="create_time" label="创建时间" width="170" />
        <el-table-column label="操作" width="184" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" :disabled="!row.available" @click="copyLink(row)">复制链接</el-button>
            <el-button v-if="can('edit')" link type="primary" :disabled="disabled" @click="open(row)">编辑</el-button>
            <el-button v-if="can('del')" link type="danger" :disabled="disabled" @click="changeSelection('del', [row])">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>
    <el-dialog v-model="dialog" :title="editing ? '编辑分类' : '新增分类'" width="min(500px, 94vw)" append-to-body>
      <el-form label-width="90px" :disabled="busy">
        <el-form-item label="上级分类"><el-select v-model="form.pid"><el-option label="顶级分类" :value="0" /><el-option v-for="row in parents" :key="row.id" :label="row.name" :value="row.id" /></el-select></el-form-item>
        <el-form-item label="名称" required><el-input v-model="form.name" maxlength="60" /></el-form-item>
        <el-form-item label="图标"><el-input v-model="form.icon" /></el-form-item>
        <el-form-item label="排序"><el-input-number v-model="form.sort" /></el-form-item>
        <el-form-item label="状态"><el-switch v-model="form.status" :active-value="1" :inactive-value="0" /></el-form-item>
        <el-form-item v-if="supportsHidden" label="隐藏分类">
          <el-switch v-model="form.hidden" :active-value="1" :inactive-value="0" />
          <div class="w-full text-xs leading-5 text-muted-foreground">隐藏后不在公开目录、全店搜索和推荐中展示，仍可通过链接访问。隐藏上级时，下级也不公开。</div>
        </el-form-item>
      </el-form>
      <template #footer><el-button :disabled="busy" @click="dialog = false">取消</el-button><el-button type="primary" :loading="busy" @click="save">保存</el-button></template>
    </el-dialog>
  </Page>
</template>
