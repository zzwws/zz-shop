<script lang="ts" setup>
import { computed, onMounted, ref } from 'vue';

import { ElButton, ElDialog, ElMessage, ElTag } from 'element-plus';

import { requestClient } from '#/api/request';
import { $t } from '#/locales';

withDefaults(defineProps<{ collapsed?: boolean }>(), { collapsed: false });

interface VersionInfo {
  canInstall: boolean;
  currentVersion: string;
  releases: { notes: string; version: string }[];
  status: 'latest' | 'unchecked' | 'update';
}

const visible = ref(false);
const loading = ref(false);
const installing = ref(false);
const info = ref<null | VersionInfo>(null);
const statusText = computed(() => {
  switch (info.value?.status) {
    case 'latest': return $t('custom.versionLatest');
    case 'update': return `${$t('custom.versionUpdateAvailable')} v${info.value.releases[0]?.version ?? ''}`;
    default: return '';
  }
});

/** 读取服务端发布检查结果，网络失败时不保留过期的页面状态。 */
async function loadVersion() {
  loading.value = true;
  try {
    info.value = await requestClient.get<VersionInfo>('/update/info');
  } catch {
    info.value = null;
  } finally {
    loading.value = false;
  }
}

/** 打开时重新检查，避免展示过期的发布状态。 */
function open() {
  visible.value = true;
  void loadVersion();
}

/** 更新入口由服务端再次校验超管身份和开关，不向其传入信任材料。 */
async function install() {
  installing.value = true;
  try {
    await requestClient.post('/update/install');
    ElMessage.success($t('custom.versionInstallSuccess'));
    await loadVersion();
  } catch {
    // 请求拦截器统一展示服务端错误。
  } finally {
    installing.value = false;
  }
}

onMounted(loadVersion);
</script>

<template>
  <button
    type="button"
    class="version-trigger"
    :title="$t('custom.versionList')"
    :aria-label="$t('custom.versionList')"
    @click="open"
  >
    <span class="version-number">v{{ info?.currentVersion || '?' }}</span>
    <ElTag v-if="info && info.status !== 'unchecked' && !collapsed" size="small" :type="info.status === 'latest' ? 'success' : info.status === 'update' ? 'danger' : 'info'">
      {{ statusText }}
    </ElTag>
  </button>
  <ElDialog v-model="visible" append-to-body :title="$t('custom.versionList')" width="min(560px, 92vw)">
    <div v-loading="loading" class="max-h-[55vh] overflow-auto">
      <div class="mb-4 flex items-center gap-2 text-sm">
        <span>{{ $t('custom.currentVersion') }}: v{{ info?.currentVersion || '?' }}</span>
        <ElTag v-if="info && info.status !== 'unchecked'" size="small" :type="info.status === 'latest' ? 'success' : 'danger'">{{ statusText }}</ElTag>
      </div>
      <div v-for="release in info?.releases || []" :key="release.version" class="border-b border-solid py-3 last:border-b-0">
        <div class="font-medium">v{{ release.version }}</div>
        <div class="mt-2 whitespace-pre-wrap break-words text-sm text-muted-foreground">{{ release.notes }}</div>
      </div>
      <div v-if="!loading && !info?.releases?.length" class="py-6 text-center text-sm text-muted-foreground">{{ $t('custom.versionNoReleases') }}</div>
    </div>
    <template #footer>
      <ElButton v-if="info?.canInstall" type="primary" :loading="installing" @click="install">{{ $t('custom.versionInstall') }}</ElButton>
      <ElButton @click="visible = false">{{ $t('custom.versionCancel') }}</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.version-trigger {
  display: flex;
  max-width: 100%;
  align-items: center;
  gap: 6px;
  overflow: hidden;
  padding: 8px;
  color: inherit;
  cursor: pointer;
}
.version-number { font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
