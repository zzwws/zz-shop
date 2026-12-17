<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { useAccessStore } from '@vben/stores';
import { ElButton, ElDatePicker, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElMessageBox, ElOption, ElPagination, ElSelect, ElSwitch, ElTable, ElTableColumn } from 'element-plus';
import { fetchCatalogDetail, fetchCatalogList, submitCatalogAction } from '#/api/shop-catalog';

const access = useAccessStore();
const rows = ref<Record<string, any>[]>([]);
const total = ref(0);
const page = ref(1);
const limit = ref(20);
const search = reactive({ code: '', commodity_id: '', status: '' });
const form = reactive<Record<string, any>>({});
const dialog = ref(false);
const editing = ref(false);
const saving = ref(false);
const grantDialog = ref(false);
const grantSaving = ref(false);
const grantForm = reactive<{ id: number; code: string; usernames: string }>({ id: 0, code: '', usernames: '' });
const grantResult = ref('');

/** 权限节点比较与系统管理页面保持一致。 */
function can(action: string) {
  const node = `shop.coupon/${action}`.toLowerCase().replaceAll('_', '');
  return (access.accessCodes ?? []).some((code) => code.toLowerCase().replaceAll('_', '') === node);
}

/** 按当前筛选和页码读取优惠券。 */
async function load() {
  const result = await fetchCatalogList('coupon', { page: page.value, limit: limit.value, search });
  rows.value = result.items;
  total.value = Number(result.total);
}

/** 编辑读取时间文本，避免将秒级时间戳直接传给 strtotime。 */
async function open(row?: Record<string, any>) {
  editing.value = !!row;
  const data = row ? (await fetchCatalogDetail('coupon', Number(row.id))).row : { num: 1, prefix: '', commodity_id: 0, category_id: 0, mode: 0, money: '', life: 1, status: 1, note: '' };
  for (const key of Object.keys(form)) delete form[key];
  Object.assign(form, data, { expire_time: data.expire_text || '' });
  dialog.value = true;
}

/** 保存前由后端统一校验范围、金额和使用次数。 */
async function save() {
  saving.value = true;
  try {
    await submitCatalogAction('coupon', editing.value ? 'edit' : 'add', form);
    dialog.value = false;
    ElMessage.success('保存成功');
    await load();
  } finally { saving.value = false; }
}

/** 删除优惠券前明确提示。 */
async function remove(row: Record<string, any>) {
  try { await ElMessageBox.confirm('确认删除此优惠券？', '删除优惠券', { type: 'warning' }); } catch { return; }
  await submitCatalogAction('coupon', 'del', { id: [row.id] });
  await load();
}

/** 状态更新成功后刷新，失败时保留原值。 */
async function changeStatus(row: Record<string, any>, value: boolean) {
  await submitCatalogAction('coupon', 'status', { id: row.id, status: value ? 1 : 0 });
  await load();
}

/** 打开定向发放弹窗，展示结果明细（成功/跳过/未找到）。 */
function openGrant(row: Record<string, any>) {
  grantForm.id = Number(row.id);
  grantForm.code = String(row.code);
  grantForm.usernames = '';
  grantResult.value = '';
  grantDialog.value = true;
}

async function grant() {
  grantSaving.value = true;
  grantResult.value = '';
  try {
    const result = await submitCatalogAction<{ granted: string[]; skipped: string[]; missing: string[] }>(
      'coupon',
      'grant',
      { id: grantForm.id, usernames: grantForm.usernames },
    );
    const parts: string[] = [];
    if (result.granted?.length) parts.push(`成功：${result.granted.join('、')}`);
    if (result.skipped?.length) parts.push(`已持有跳过：${result.skipped.join('、')}`);
    if (result.missing?.length) parts.push(`未找到会员：${result.missing.join('、')}`);
    grantResult.value = parts.join('；') || '没有可发放的会员';
    await load();
  } finally {
    grantSaving.value = false;
  }
}
onMounted(load);
</script>

<template>
  <Page title="优惠券">
    <div class="rounded bg-background p-4">
      <el-form inline @submit.prevent="page = 1; load()">
        <el-form-item label="券码"><el-input v-model="search.code" clearable /></el-form-item>
        <el-form-item label="商品ID"><el-input v-model="search.commodity_id" clearable /></el-form-item>
        <el-form-item label="状态"><el-select v-model="search.status" clearable style="width: 110px"><el-option label="启用" value="1" /><el-option label="停用" value="0" /></el-select></el-form-item>
        <el-button native-type="submit" type="primary">搜索</el-button><el-button v-if="can('add')" type="primary" @click="open()">生成优惠券</el-button>
      </el-form>
      <el-table :data="rows" row-key="id">
        <el-table-column prop="id" label="ID" width="80" /><el-table-column prop="code" label="券码" min-width="200" />
        <el-table-column prop="commodity_id" label="商品ID" width="90" /><el-table-column prop="category_id" label="分类ID" width="90" />
        <el-table-column prop="mode_text" label="抵扣" min-width="140" /><el-table-column prop="life" label="总次数" width="90" /><el-table-column prop="use_life" label="已使用" width="90" />
        <el-table-column prop="expire_text" label="到期时间" width="170" /><el-table-column prop="note" label="备注" min-width="150" />
        <el-table-column label="状态" width="90"><template #default="{ row }"><el-switch :model-value="Number(row.status) === 1" :disabled="!can('status')" @change="(value: boolean | string | number) => changeStatus(row, Boolean(value))" /></template></el-table-column>
        <el-table-column label="操作" width="124" fixed="right">
          <template #default="{ row }">
            <!-- 用固定间距替代按钮的默认左边距，让三个操作能排在一行。 -->
            <div class="flex flex-wrap items-center gap-1.5">
              <el-button class="!m-0 !px-0" v-if="can('edit')" link type="primary" @click="open(row)">编辑</el-button>
              <el-button class="!m-0 !px-0" v-if="can('grant') && row.grant_available" link type="success" @click="openGrant(row)">发放</el-button>
              <el-button class="!m-0 !px-0" v-if="can('del')" link type="danger" @click="remove(row)">删除</el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
      <el-pagination v-model:current-page="page" v-model:page-size="limit" class="mt-4" layout="total, prev, pager, next, sizes" :total="total" @current-change="load" @size-change="load" />
    </div>
    <el-dialog v-model="dialog" :title="editing ? '编辑优惠券' : '生成优惠券'" width="520px" append-to-body>
      <el-form label-width="110px">
        <template v-if="!editing"><el-form-item label="生成数量"><el-input-number v-model="form.num" :min="1" :max="1000" /></el-form-item><el-form-item label="券码前缀"><el-input v-model="form.prefix" maxlength="8" /></el-form-item><el-form-item label="商品ID"><el-input-number v-model="form.commodity_id" :min="0" /><span class="ml-2">0 为不限制</span></el-form-item><el-form-item label="分类ID"><el-input-number v-model="form.category_id" :min="0" /><span class="ml-2">0 为不限制</span></el-form-item></template>
        <el-form-item label="抵扣方式"><el-select v-model="form.mode"><el-option label="固定金额" :value="0" /><el-option label="单价百分比" :value="1" /></el-select></el-form-item>
        <el-form-item label="抵扣数值"><el-input v-model="form.money" /></el-form-item><el-form-item label="总使用次数"><el-input-number v-model="form.life" :min="1" /></el-form-item>
        <el-form-item label="到期时间"><el-date-picker v-model="form.expire_time" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="留空表示永久" /></el-form-item>
        <el-form-item v-if="editing" label="状态"><el-switch v-model="form.status" :active-value="1" :inactive-value="0" /></el-form-item><el-form-item label="备注"><el-input v-model="form.note" maxlength="64" /></el-form-item>
      </el-form>
      <template #footer><el-button @click="dialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="save">保存</el-button></template>
    </el-dialog>
    <el-dialog v-model="grantDialog" :title="`定向发放：${grantForm.code}`" width="520px" append-to-body>
      <el-form label-width="110px">
        <el-form-item label="会员用户名"><el-input v-model="grantForm.usernames" placeholder="多个用户名用英文逗号分隔，最多100个" /></el-form-item>
      </el-form>
      <p v-if="grantResult" class="mb-2 text-sm" style="white-space: pre-wrap">{{ grantResult }}</p>
      <p class="text-muted-foreground text-xs">发放后仅这些会员可凭券码使用；重复发放自动跳过。核销仍按优惠券总次数计算。</p>
      <template #footer><el-button @click="grantDialog = false">关闭</el-button><el-button type="primary" :loading="grantSaving" @click="grant">发放</el-button></template>
    </el-dialog>
  </Page>
</template>
