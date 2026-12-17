<script lang="ts" setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Page } from '@vben/common-ui';
import { ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElMessageBox, ElOption, ElPagination, ElRadio, ElRadioGroup, ElSelect, ElSwitch, ElTable, ElTableColumn, ElTag, ElLoading } from 'element-plus';

// 局部注册加载指令，避免依赖应用是否全局安装 Element Plus。
const vLoading = ElLoading.directive;
import { fetchShopDetail, fetchShopList, submitShopAction, type ShopResource } from '#/api/shop-operations';
import RichTextEditor from '#/views/shop/components/rich-text-editor.vue';
import RichTextPreview from '#/views/shop/components/rich-text-preview.vue';
import { hasNode } from '#/views/system/management/modules';

type ListResource = Exclude<ShopResource, 'config'>;
type Column = { key: string; label: string; minWidth?: number; width?: number };
const props = defineProps<{ resource: ListResource }>();
// 会员行同时出现编辑和调整余额；工单行同时出现详情、关闭和删除。
const actionColumnWidths: Record<ListResource, number> = { user: 190, level: 110, ticket: 175, message: 75 };
/** 将运营状态映射为标签类型；未知状态保持中性展示。 */
function statusTagType(value: unknown) {
  const key = Number(value);
  if (key === 0) return 'warning';
  if (key === 1) return 'success';
  if (key === 2) return 'primary';
  if (key === 3) return 'info';
  return 'info';
}
const route = useRoute();
const rows = ref<any[]>([]); const total = ref(0); const page = ref(1); const limit = ref(20);
const search = reactive<Record<string, any>>({}); const loading = ref(false);
const visible = ref(false); const mode = ref(''); const form = reactive<Record<string, any>>({});
const levels = ref<any[]>([]); const messages = ref<any[]>([]);
// 工单详情读取、回复与群发消息各自独立挂起状态，防止连点产生空回复或重复群发（服务端同样校验）
const detailBusy = ref(false); const replyBusy = ref(false); const messageBusy = ref(false);
const columns: Record<string, Column[]> = {
 user: [{key:'id',label:'ID',width:70},{key:'username',label:'用户名',width:130},{key:'email',label:'邮箱'},{key:'phone',label:'手机',width:130},{key:'balance',label:'余额',width:100},{key:'total_recharge',label:'成长值',width:100},{key:'level_name',label:'等级',width:110},{key:'login_time_text',label:'最近登录',width:170},{key:'create_time_text',label:'注册时间',width:170}],
 level: [{key:'id',label:'ID',width:70},{key:'name',label:'等级名称',minWidth:160},{key:'recharge',label:'成长值门槛',minWidth:130},{key:'discount',label:'折扣%',minWidth:90},{key:'commission',label:'佣金%',minWidth:90},{key:'sort',label:'排序',minWidth:150}],
 ticket: [{key:'ticket_no',label:'工单号',width:150},{key:'username',label:'会员',width:130},{key:'title',label:'标题',minWidth:220},{key:'type_name',label:'类型',width:110},{key:'priority_name',label:'优先级',width:100},{key:'status_name',label:'状态',width:145},{key:'manage_unread',label:'未读',width:80},{key:'last_time_text',label:'最后回复',width:190}],
 message: [{key:'id',label:'ID',width:65},{key:'title',label:'标题',minWidth:200},{key:'content',label:'内容',minWidth:260},{key:'audience_name_display',label:'范围',width:110},{key:'audience_name',label:'接收对象',width:120},{key:'recipient_count',label:'人数',width:90},{key:'manage_name',label:'操作人',width:110},{key:'create_time_text',label:'发送时间',width:170}],
};
/** 判断当前操作的节点权限。 */
function can(action: string) { return hasNode(`shop.${props.resource}/${action}`); }
let latestQuery = 0;
/** 查询当前页；快速切换工单筛选时仅使用最后一次请求的结果。 */
async function load() {
 const queryId = ++latestQuery;
 loading.value = true;
 try {
  const data = await fetchShopList(props.resource, { page: page.value, limit: limit.value, search: { ...search } });
  if (queryId === latestQuery) {
   rows.value = data.items;
   total.value = Number(data.total);
  }
 } finally {
  if (queryId === latestQuery) loading.value = false;
 }
}
/** 从第一页重新搜索。 */
function query() { page.value = 1; void load(); }
/** 读取工单详情与消息（首次进入与回复后刷新共用同一读取函数）。 */
async function readTicket(id: number) {
 if (detailBusy.value) return null;
 detailBusy.value = true;
 try {
  const data = await submitShopAction<{ messages: any[]; row: Record<string, any> }>('ticket', 'detail', { id });
  return { row: data.row, messages: data.messages };
 } finally { detailBusy.value = false; }
}

/** 打开编辑、余额调整或消息发送对话框。 */
async function open(action: string, row: any = {}) {
 if (visible.value || detailBusy.value) return;
 row = { ...row }; mode.value = action; Object.keys(form).forEach((key) => delete form[key]);
 if (props.resource === 'user' && action === 'edit') { const data = await fetchShopDetail('user', 'edit', { id: row.id }); Object.assign(form, data.row, { password: '' }); levels.value = data.levels; }
 else if (props.resource === 'ticket' && action === 'detail') { const data = await readTicket(row.id); if (!data) return; Object.assign(form, data.row, { reply: form.reply || '' }); messages.value = data.messages; void load(); }
 else if (props.resource === 'level') { Object.assign(form, { name:'', recharge:0, discount:100, commission:0, sort:0, status:1 }, row); for (const key of ['recharge', 'discount', 'commission', 'sort', 'status']) form[key] = Number(form[key]); }
 else if (action === 'adjust') Object.assign(form, { id:row.id, type:1, amount:0, log:'' });
 else if (props.resource === 'message') Object.assign(form, { audience:0, audience_id:0, title:'', content:'' });
 visible.value = true;
}
/** 提交表单并刷新列表。 */
async function save() { const action = mode.value; const payload = { ...form }; await submitShopAction(props.resource, action, payload); ElMessage.success('操作成功'); visible.value = false; await load(); }
/** 删除或关闭前要求明确确认。 */
async function confirmAction(action: string, row: any) { await ElMessageBox.confirm(action === 'del' ? '确认删除该记录？此操作不可撤销。' : '确认关闭工单？', '操作确认', { type:'warning' }); await submitShopAction(props.resource, action, { id:row.id }); ElMessage.success('操作成功'); await load(); }
/** 立即提交状态或排序变更，失败时以服务端数据恢复。 */
async function change(action: string, row: any, value: number) { try { await submitShopAction(props.resource, action, { id:row.id, [action === 'sort' ? 'value' : 'status']:value }); ElMessage.success('操作成功'); } finally { await load(); } }
/** 回复编辑器实例：用编辑器的文档结构判断“只有空段落”的内容。 */
const replyEditor = ref<InstanceType<typeof RichTextEditor> | null>(null);
/** 群发编辑器实例：同上。 */
const messageEditor = ref<InstanceType<typeof RichTextEditor> | null>(null);

/** 发送客服回复并重新读取会话。 */
async function reply() {
 if (replyBusy.value || detailBusy.value) return;
 // 富文本提交 content_format:'html'，content 为 Tiptap 输出的 HTML 字符串
 const content = String(form.reply || '').trim();
 if (!content || replyEditor.value?.isEmpty) { ElMessage.warning('请输入回复内容'); return; }
 replyBusy.value = true;
 const ticketId = form.id;
 let sent = false;
 try {
  await submitShopAction('ticket', 'reply', { id: ticketId, content, content_format: 'html' });
  sent = true;
  ElMessage.success('回复成功');
 } finally { replyBusy.value = false; }
 // 发送期间对话框可能已关闭并打开了另一单，只有仍是同一张工单时才清草稿与刷新会话
 if (!sent || !visible.value || form.id !== ticketId) return;
 // 发送已成功：先清空草稿，再刷新会话。这样即使刷新失败，再点“回复”也不会重复发送。
 form.reply = '';
 try {
  const data = await readTicket(ticketId);
  if (data && form.id === ticketId) messages.value = data.messages;
 } catch {
  ElMessage.warning('回复已发送，会话刷新失败，请重新打开工单查看');
 }
}

/** 群发消息提交，与工单回复一样带 HTML 格式标记。 */
async function saveMessage() {
 if (messageBusy.value) return;
 // 群发正文同样按 HTML 提交，避免富文本格式在纯文本链路中被截断
 const content = String(form.content || '').trim();
 if (!content || messageEditor.value?.isEmpty) { ElMessage.warning('请输入消息内容'); return; }
 messageBusy.value = true;
 try {
  await submitShopAction('message', 'add', { ...form, content, content_format: 'html' });
  ElMessage.success('发送成功');
  visible.value = false;
  await load();
 } finally { messageBusy.value = false; }
}
/** 清除原筛选后应用工单待办状态，0 表示待客服处理。 */
function applyTicketStatus() {
 for (const key of Object.keys(search)) delete search[key];
 const status = route.query.status;
 if (typeof status === 'string' && /^[0-3]$/.test(status)) search.status = Number(status);
 page.value = 1;
 return load();
}
watch(() => route.query.status, () => {
 if (props.resource === 'ticket' && route.name === 'Shop-ticket') return applyTicketStatus();
});
onMounted(() => props.resource === 'ticket' ? applyTicketStatus() : load());
</script>
<template>
 <Page auto-content-height>
  <div class="bg-bg p-4">
   <el-form inline @submit.prevent="query">
    <template v-if="resource === 'user'"><el-form-item label="ID"><el-input v-model="search.id" clearable /></el-form-item><el-form-item label="用户名"><el-input v-model="search.username" clearable /></el-form-item><el-form-item label="邮箱"><el-input v-model="search.email" clearable /></el-form-item></template>
    <template v-if="resource === 'ticket'"><el-form-item label="工单号"><el-input v-model="search.ticket_no" clearable /></el-form-item><el-form-item label="会员"><el-input v-model="search.username" clearable /></el-form-item></template>
    <el-form-item v-if="resource === 'message'" label="标题"><el-input v-model="search.title" clearable /></el-form-item>
    <el-form-item v-if="resource === 'ticket' || resource === 'user'" label="状态"><el-select v-model="search.status" clearable style="width:140px"><el-option v-for="item in (resource === 'user' ? [{label:'正常',value:1},{label:'封禁',value:0}] : [{label:'待客服处理',value:0},{label:'等待用户回复',value:1},{label:'已解决',value:2},{label:'已关闭',value:3}])" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
    <el-form-item><el-button type="primary" native-type="submit">搜索</el-button><el-button @click="Object.keys(search).forEach(k => delete search[k]); query()">重置</el-button></el-form-item>
   </el-form>
   <el-button v-if="(resource === 'level' || resource === 'message') && can('add')" type="primary" class="mb-3" @click="open('add')">{{ resource === 'message' ? '发送消息' : '新增等级' }}</el-button>
   <el-table v-loading="loading" :data="rows" border class="w-full">
    <el-table-column v-for="col in columns[resource]" :key="col.key" :prop="col.key" :label="col.label" :width="col.width" :min-width="col.minWidth ?? (col.key === 'email' ? 220 : 120)" :show-overflow-tooltip="!['email', 'title', 'content', 'login_time_text', 'create_time_text', 'last_time_text'].includes(col.key)">
     <template #default="scope">
      <el-input-number v-if="resource === 'level' && col.key === 'sort'" :model-value="Number(scope.row.sort)" :disabled="!can('sort')" controls-position="right" style="width: 120px" @change="(v: number | undefined) => change('sort', scope.row, Number(v ?? 0))" />
      <el-tag v-else-if="col.key === 'status_name'" :type="statusTagType(scope.row.status)">{{ scope.row.status_name }}</el-tag>
      <span v-else-if="['email', 'title'].includes(col.key)" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ scope.row[col.key] }}</span>
      <!-- 服务端提供 content_html 时按富文本预览，否则按纯文本保留换行 -->
      <RichTextPreview v-else-if="col.key === 'content'" :html="scope.row.content_html" :text="scope.row.content" />
      <span v-else-if="['login_time_text', 'create_time_text', 'last_time_text'].includes(col.key)" style="white-space: nowrap">{{ scope.row[col.key] }}</span>
      <span v-else>{{ scope.row[col.key] }}</span>
     </template>
    </el-table-column>
    <el-table-column v-if="resource === 'level'" label="状态" width="100"><template #default="scope"><el-switch :model-value="Number(scope.row.status)" :active-value="1" :inactive-value="0" :disabled="!can('status')" @change="(v: any) => change('status', scope.row, Number(v))" /></template></el-table-column>
    <el-table-column label="操作" :width="actionColumnWidths[resource]" fixed="right"><template #default="scope">
     <el-button v-if="(resource === 'user' || resource === 'level') && can('edit')" link type="primary" @click="open('edit', scope.row)">编辑</el-button>
     <el-button v-if="resource === 'user' && can('adjust')" link type="primary" @click="open('adjust', scope.row)">调整余额</el-button>
     <el-button v-if="resource === 'ticket' && can('detail')" link type="primary" @click="open('detail', scope.row)">详情</el-button>
     <el-button v-if="resource === 'ticket' && can('close') && Number(scope.row.status) !== 3" link type="warning" @click="confirmAction('close', scope.row)">关闭</el-button>
     <el-button v-if="can('del')" link type="danger" @click="confirmAction('del', scope.row)">删除</el-button>
    </template></el-table-column>
   </el-table>
   <el-pagination v-model:current-page="page" v-model:page-size="limit" class="mt-4" layout="total, sizes, prev, pager, next" :total="total" :page-sizes="[10,20,50,100]" @current-change="load" @size-change="query" />
  </div>
  <!-- 宽度用 min() 收敛，窄屏下对话框不超出视口；工单会话多时内容区内部滚动 -->
  <el-dialog v-model="visible" :title="mode === 'detail' ? '工单详情' : mode === 'adjust' ? '调整余额' : mode === 'add' ? '新增' : '编辑'" width="min(640px, 94vw)" destroy-on-close>
   <template v-if="resource === 'ticket'"><p>{{ form.ticket_no }}　{{ form.title }}　{{ form.username }}</p><div class="ticket-scroll"><div v-for="item in messages" :key="item.id" class="my-3 rounded border border-border p-3"><p class="mb-1 text-sm font-semibold">{{ item.sender_name }}（{{ item.create_time }}）</p><RichTextPreview :html="Number(item.sender) === 1 ? item.content_html : ''" :text="item.content" /></div></div><RichTextEditor v-if="can('reply') && Number(form.status) !== 3" ref="replyEditor" v-model="form.reply" :min-height="160" /><el-button v-if="can('reply') && Number(form.status) !== 3" type="primary" class="mt-3" :loading="replyBusy" :disabled="replyBusy" @click="reply">回复</el-button></template>
   <el-form v-else label-width="110px">
    <template v-if="resource === 'user' && mode === 'edit'"><el-form-item label="用户名">{{ form.username }}</el-form-item><el-form-item label="邮箱"><el-input v-model="form.email" /></el-form-item><el-form-item label="手机"><el-input v-model="form.phone" /></el-form-item><el-form-item label="会员等级"><el-select v-model="form.level_id"><el-option label="普通会员" :value="0" /><el-option v-for="l in levels" :key="l.id" :label="l.name" :value="l.id" /></el-select></el-form-item><el-form-item label="支付宝"><el-input v-model="form.alipay" /></el-form-item><el-form-item label="微信"><el-input v-model="form.wechat" /></el-form-item><el-form-item label="重置密码"><el-input v-model="form.password" type="password" show-password placeholder="留空不修改" /></el-form-item></template>
    <template v-if="mode === 'adjust'"><el-form-item label="调整方向"><el-radio-group v-model="form.type"><el-radio :value="1">增加</el-radio><el-radio :value="0">减少</el-radio></el-radio-group></el-form-item><el-form-item label="金额"><el-input-number v-model="form.amount" :min="0" :precision="2" /></el-form-item><el-form-item label="原因"><el-input v-model="form.log" /></el-form-item></template>
    <template v-if="resource === 'level'"><el-form-item label="名称"><el-input v-model="form.name" maxlength="32" /></el-form-item><el-form-item label="成长值门槛"><el-input-number v-model="form.recharge" :min="0" :precision="2" /></el-form-item><el-form-item label="折扣%"><el-input-number v-model="form.discount" :min="0.01" :max="100" :precision="2" /></el-form-item><el-form-item label="佣金%"><el-input-number v-model="form.commission" :min="0" :max="100" :precision="2" /></el-form-item><el-form-item label="排序"><el-input-number v-model="form.sort" /></el-form-item><el-form-item label="状态"><el-switch v-model="form.status" :active-value="1" :inactive-value="0" /></el-form-item></template>
    <template v-if="resource === 'message'"><el-form-item label="接收范围"><el-select v-model="form.audience"><el-option label="全体会员" :value="0" /><el-option label="指定等级" :value="1" /><el-option label="指定会员" :value="2" /></el-select></el-form-item><el-form-item v-if="form.audience !== 0" :label="form.audience === 1 ? '等级ID' : '会员ID'"><el-input-number v-model="form.audience_id" :min="1" /></el-form-item><el-form-item label="标题"><el-input v-model="form.title" maxlength="100" /></el-form-item><el-form-item label="内容"><RichTextEditor ref="messageEditor" v-model="form.content" /></el-form-item></template>
   </el-form>
   <template v-if="resource !== 'ticket'" #footer><el-button @click="visible = false">取消</el-button><el-button v-if="resource !== 'message'" type="primary" @click="save">保存</el-button><el-button v-else type="primary" :loading="messageBusy" :disabled="messageBusy" @click="saveMessage">发送</el-button></template>
  </el-dialog>
 </Page>
</template>

<style scoped>
/* 工单会话区限高并内部滚动，避免对话框随消息增长超出屏幕 */
.ticket-scroll {
  max-height: 40vh;
  overflow-y: auto;
}
/* 编辑器在弹窗内按容器宽度自适应，长内容不横向溢出 */
.ticket-scroll :deep(.vben-tiptap),
.rich-text-form :deep(.vben-tiptap) {
  width: 100%;
  max-width: 100%;
  min-width: 0;
}
</style>
