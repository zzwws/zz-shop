<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 系统管理统一入口（动态路由 component: '/system/management/index'）
 *
 * 模块由路由 meta.resource 决定（user/role/dept/post/menu/node/log/notice/ip/
 * quick/upload/config）。同一组件被多个菜单复用，切换模块时
 * 以 :key 强制重挂载内部实现，保证表格/搜索/表单按新模块配置重建。
 */
import { computed } from 'vue';
import { useRoute } from 'vue-router';

import { ElAlert } from 'element-plus';

import ConfigPanel from './config-panel.vue';
import Management from './management.vue';

const route = useRoute();

/** 当前模块资源名（后端菜单下发的 meta.resource） */
const resource = computed(() => String(route.meta.resource ?? ''));
/** 配置为独立面板，不走表格实现 */
const isConfigPanel = computed(() => resource.value === 'config');
</script>

<template>
  <!-- 面板类模块 -->
  <ConfigPanel v-if="isConfigPanel" />
  <!-- 表格类模块（按 resource 重挂载，避免菜单互切时复用旧模块配置） -->
  <Management v-else-if="resource" :key="resource" :resource="resource" />
  <ElAlert
    v-else
    :closable="false"
    class="m-4"
    :description="$t('system.thisMenuHasNoModuleResourceRouteMeta')"
    :title="$t('system.missingModuleConfiguration')"
    type="warning"
  />
</template>
