<script lang="ts" setup>
import type { NotificationItem } from '@vben/layouts';

import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRouter } from 'vue-router';

import { Notification } from '@vben/layouts';
import { ElButton, ElDialog, ElEmpty, ElMessageBox, ElPagination } from 'element-plus';

import { getNoticesApi } from '#/api/core/auth';
import { requestClient } from '#/api/request';
import { $t } from '#/locales';

interface InboxRow {
  id: number;
  type: string;
  title: string;
  content: string;
  url: string;
  is_read: number;
  create_time: number;
}

const router = useRouter();
const items = ref<NotificationItem[]>([]);
const unread = ref(0);
const page = ref(1);
const total = ref(0);
const dialogVisible = ref(false);
/** 红点只由当前账号收件箱的未读数量决定，全部已读后即消失。 */
const showDot = computed(() => unread.value > 0);

/** 拉取收件箱，红点按全量未读数计算，而不是仅依赖当前页。 */
async function load() {
  let data: { items: InboxRow[]; unread: number; total: number };
  try {
    data = await requestClient.get<{ items: InboxRow[]; unread: number; total: number }>(
      '/auth/notifications', { params: { page: page.value } },
    );
  } catch {
    // 请求层负责展示错误；不要把定时刷新变成未处理的 Promise 异常。
    return;
  }
  unread.value = Number(data.unread);
  total.value = Number(data.total);
  items.value = data.items.map((row) => ({
    avatar: '',
    date: new Date(Number(row.create_time) * 1000).toLocaleString(),
    id: row.id,
    isRead: Number(row.is_read) === 1,
    link: row.url,
    message: row.content,
    title: row.title,
    type: row.type,
  }));
}

/** 服务端成功后重新读取，避免失败时产生虚假的已读或删除状态。 */
async function action(name: string, id?: number | string) {
  await requestClient.post('/auth/notificationaction', { action: name, id });
  await load();
}

/** 链接再次校验，避免历史脏数据或接口被篡改触发危险协议。 */
function safeUrl(url: string): boolean {
  if (!url || /[\u0000- \u007f\\]/.test(url)) return false;
  if (url.startsWith('/')) return !url.startsWith('//');
  try {
    const parsed = new URL(url);
    return ['http:', 'https:'].includes(parsed.protocol) && /^https?:\/\//i.test(url);
  } catch {
    return false;
  }
}

/** 点击通知先持久化已读，随后展示完整内容并按需跳转。 */
async function openItem(item: NotificationItem) {
  if (!item.isRead) await action('read', item.id);
  try {
    await ElMessageBox.confirm(item.message, item.title, {
      confirmButtonText: $t(item.link && safeUrl(item.link) ? 'custom.openLink' : 'custom.confirm'),
      showCancelButton: Boolean(item.link && safeUrl(item.link)),
    });
    if (item.link && safeUrl(item.link)) {
      if (/^https?:\/\//i.test(item.link)) window.open(item.link, '_blank', 'noopener,noreferrer');
      else await router.push(item.link);
    }
  } catch {
    // 用户关闭弹窗不改变已读状态。
  }
}

/** 公告独立于收件箱：查看公告不产生或修改个人已读/删除状态。 */
async function viewAnnouncements() {
  const rows = await getNoticesApi();
  if (!rows.length) {
    await ElMessageBox.alert($t('custom.noAnnouncements'), $t('custom.announcements'));
    return;
  }
  await ElMessageBox.alert(rows.map((row) => `${row.title}\n${row.content}`).join('\n\n'), $t('custom.announcements'));
}

/** 查看全部使用分页收件箱，同时提供公告阅读入口。 */
function viewAll() {
  dialogVisible.value = true;
}

/** 切换收件箱页后重新读取服务端状态。 */
async function changePage(value: number) {
  page.value = value;
  await load();
}

let refreshTimer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  void load();
  // 定时刷新使其他业务产生的通知无需重载页面即可显示。
  refreshTimer = setInterval(() => { if (!document.hidden) void load(); }, 60_000);
});
onUnmounted(() => { if (refreshTimer) clearInterval(refreshTimer); });
</script>

<template>
  <Notification
    :dot="showDot"
    :notifications="items"
    @read="(item) => action('read', item.id)"
    @remove="(item) => action('delete', item.id)"
    @make-all="action('read_all')"
    @clear="action('clear')"
    @on-click="openItem"
    @view-all="viewAll"
  />
  <el-dialog v-model="dialogVisible" append-to-body :title="$t('custom.inbox')" top="5vh" width="min(700px, 95vw)">
    <el-button @click="viewAnnouncements">{{ $t('custom.viewAnnouncements') }}</el-button>
    <div class="inbox-list">
      <el-empty v-if="!items.length" :description="$t('custom.noNotifications')" />
      <div v-for="item in items" :key="item.id" class="border-b py-3">
        <button class="text-left font-medium" @click="openItem(item)">
          {{ item.isRead ? '' : $t('custom.unread') }}{{ item.title }}
        </button>
        <div class="text-sm text-muted-foreground">{{ item.message }}</div>
        <div class="text-xs text-muted-foreground">{{ item.date }}</div>
        <el-button v-if="!item.isRead" link @click="action('read', item.id)">{{ $t('custom.markRead') }}</el-button>
        <el-button link type="danger" @click="action('delete', item.id)">{{ $t('custom.delete') }}</el-button>
      </div>
    </div>
    <el-pagination :current-page="page" :page-size="50" :total="total" layout="prev, pager, next" @current-change="changePage" />
  </el-dialog>
</template>

<style scoped>
/* 限制消息列表高度，让较小屏幕和消息较多时仍能看到分页。 */
.inbox-list {
  max-height: max(5rem, calc(90vh - 12rem));
  overflow-y: auto;
  overflow-wrap: anywhere;
}
</style>
