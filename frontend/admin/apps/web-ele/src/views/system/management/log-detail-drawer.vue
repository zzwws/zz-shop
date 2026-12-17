<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 日志详情抽屉（由 index.vue 通过 connectedComponent 挂载）
 * 数据经 POST /system.log/detail {id} 获取，展示请求与回调等完整信息
 */
import { ref } from 'vue';

import { useVbenDrawer } from '@vben/common-ui';

import { ElAlert, ElDescriptions, ElDescriptionsItem } from 'element-plus';

import { submitSystemAction } from '#/api/system';

const detail = ref<null | Record<string, any>>(null);
const loading = ref(false);

/** 格式化请求/回调数据列（JSON 串美化展示；空值显示占位） */
function formatPayload(value: unknown): string {
  if (value === null || value === undefined || value === '') {
    return $t('system.none2');
  }
  if (typeof value === 'string') {
    try {
      return JSON.stringify(JSON.parse(value), null, 2);
    } catch {
      return value;
    }
  }
  return JSON.stringify(value, null, 2);
}

const [Drawer, drawerApi] = useVbenDrawer<number>({
  footer: false,
  onOpenChange(open) {
    if (open) {
      load();
    }
  },
});

/** 拉取日志详情（失败提示由全局拦截器弹出） */
async function load() {
  const id = drawerApi.getData();
  if (!id) {
    return;
  }
  loading.value = true;
  try {
    detail.value = await submitSystemAction('log', 'detail', { id });
  } catch {
    detail.value = null;
  } finally {
    loading.value = false;
  }
}
</script>

<script lang="ts">
// connectedComponent 模式要求暴露内部 api 供外部 setData/open
export default {};
</script>

<template>
  <Drawer class="w-[640px]" :title="$t('system.logDetails')">
    <div v-loading="loading">
      <template v-if="detail">
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="ID">{{ detail.id }}</ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.user')">
            {{ detail.username ?? detail.uid }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.requestTitle')" :span="2">
            {{ detail.title }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.content')" :span="2">
            {{ detail.content }}
          </ElDescriptionsItem>
          <ElDescriptionsItem label="IP">{{ detail.ip }}</ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.createdAt')">
            {{ detail.create_time }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.region')">
            {{ detail.region || '-' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.carrier')">
            {{ detail.isp || '-' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.system')">
            {{ detail.os || '-' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.browser')">
            {{ detail.browser || '-' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.device')">
            {{ detail.equipment || '-' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.requestMethod')">
            {{ detail.route_type }}
          </ElDescriptionsItem>
          <ElDescriptionsItem :label="$t('system.route')" :span="2">
            {{ detail.route_url }}
          </ElDescriptionsItem>
        </ElDescriptions>

        <ElAlert
          v-if="detail.request_data"
          class="mt-3"
          :closable="false"
          :title="$t('system.requestData')"
          type="info"
        />
        <pre
          v-if="detail.request_data"
          class="mt-1 max-h-60 overflow-auto rounded-sm bg-muted p-2 text-xs"
          >{{ formatPayload(detail.request_data) }}</pre>

        <ElAlert
          v-if="detail.callback_data"
          class="mt-3"
          :closable="false"
          :title="$t('system.responseData')"
          type="info"
        />
        <pre
          v-if="detail.callback_data"
          class="mt-1 max-h-60 overflow-auto rounded-sm bg-muted p-2 text-xs"
          >{{ formatPayload(detail.callback_data) }}</pre>
      </template>
    </div>
  </Drawer>
</template>
