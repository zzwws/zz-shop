<script lang="ts" setup>
/**
 * 顶栏下载中心弹窗：替代旧菜单式下载管理页
 * 数据源 POST /system.download/index（后端按数据权限隔离：非超管仅见自己的任务）。
 * 仅 status=1（导出成功）且带链接的记录可下载；等待/失败态只做状态展示。
 */
import { ref } from 'vue';

import { IconifyIcon } from '@vben/icons';

import { ElButton, ElDialog, ElMessage, ElPagination, ElTag } from 'element-plus';

import { requestClient } from '#/api/request';
import { $t } from '#/locales';

interface DownloadRow {
  create_time: string;
  id: number;
  msg: string;
  status: number | string;
  title: string;
  url: string;
}

const visible = ref(false);
const loading = ref(false);
const rows = ref<DownloadRow[]>([]);
const page = ref(1);
const total = ref(0);

const STATUS_TEXT: Record<string, string> = {
  0: 'custom.downloadWaiting',
  1: 'custom.downloadSuccess',
  2: 'custom.downloadFailed',
  3: 'custom.downloadProgress',
};

const STATUS_TYPE: Record<string, 'danger' | 'info' | 'primary' | 'warning'> = {
  0: 'info',
  1: 'primary',
  2: 'danger',
  3: 'warning',
};

/** 打开弹窗并拉取最近任务（每次打开都刷新，保证看到最新导出结果） */
async function open() {
  visible.value = true;
  page.value = 1;
  await load();
}

/** 分页读取下载任务，避免旧记录无法查看。 */
async function load() {
  loading.value = true;
  try {
    const data = await requestClient.post<{ items: DownloadRow[]; total: number }>(
      '/system.download/index',
      { limit: 10, page: page.value },
    );
    rows.value = data?.items ?? [];
    total.value = data?.total ?? 0;
  } catch {
    // 清空旧页，避免错误时把过期结果误认为最新任务。
    rows.value = [];
    total.value = 0;
  } finally {
    loading.value = false;
  }
}

/** 下载文件：带 noopener 防新窗口反向操控本页 */
function download(row: DownloadRow) {
  if (!row.url) {
    ElMessage.warning($t('custom.downloadMissing'));
    return;
  }
  // 仅打开站内地址或 HTTP(S) 链接，拒绝 javascript 等不安全协议。
  try {
    const url = new URL(row.url, window.location.origin);
    if (!['http:', 'https:'].includes(url.protocol) || /^\/\//.test(row.url) || /[\u0000- \\]/.test(row.url)) {
      throw new Error('invalid url');
    }
    window.open(url.href, '_blank', 'noopener,noreferrer');
  } catch {
    ElMessage.warning($t('custom.downloadInvalid'));
  }
}

</script>

<template>
  <span class="mr-1 flex-center h-full" @click.stop>
    <ElButton circle text :aria-label="$t('custom.downloadCenter')" :title="$t('custom.downloadCenter')" @click="open">
      <IconifyIcon icon="lucide:download" class="text-base" />
    </ElButton>
  </span>
  <ElDialog v-model="visible" append-to-body :title="$t('custom.downloadCenter')" width="560px">
    <div v-loading="loading" class="max-h-[420px] overflow-auto">
      <div
        v-for="row in rows"
        :key="row.id"
        class="flex items-center justify-between gap-2 border-b border-solid py-2 last:border-b-0"
      >
        <div class="min-w-0 flex-1">
          <div class="truncate text-sm" :title="row.title">{{ row.title }}</div>
          <div class="text-xs text-muted-foreground">
            {{ row.create_time }}
            <span v-if="row.msg && String(row.status) !== '1'" class="ml-1 text-destructive">
              {{ row.msg }}
            </span>
          </div>
        </div>
        <ElTag :type="STATUS_TYPE[String(row.status)] ?? 'info'" size="small">
          {{ $t(STATUS_TEXT[String(row.status)] ?? 'custom.unknown') }}
        </ElTag>
        <ElButton
          v-if="String(row.status) === '1' && row.url"
          link
          type="primary"
          @click="download(row)"
        >
          {{ $t('custom.download') }}
        </ElButton>
      </div>
      <div v-if="!loading && rows.length === 0" class="py-8 text-center text-sm text-muted-foreground">
        {{ $t('custom.downloadEmpty') }}
      </div>
    </div>
    <ElPagination
      v-if="total > 10"
      v-model:current-page="page"
      :disabled="loading"
      :page-size="10"
      :total="total"
      class="mt-3"
      layout="prev, pager, next"
      @current-change="load"
    />
  </ElDialog>
</template>
