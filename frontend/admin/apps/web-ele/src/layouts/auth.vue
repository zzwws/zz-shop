<script lang="ts" setup>
import { computed } from 'vue';

import { AuthPageLayout } from '@vben/layouts';
import { preferences } from '@vben/preferences';

import { siteBrand } from '#/api/core/auth';

const appName = computed(() => siteBrand.logoTitle || preferences.app.name);
const logo = computed(() => siteBrand.logoImage || preferences.logo.source);
const logoDark = computed(() => siteBrand.logoImage || preferences.logo.sourceDark);
</script>

<template>
  <AuthPageLayout
    :app-name="appName"
    :logo="logo"
    :logo-dark="logoDark"
    page-description="登录后台，管理商品、订单与会员"
    page-title="店铺管理后台"
  >
    <!-- 自定义工具栏 -->
    <!-- <template #toolbar></template> -->
  </AuthPageLayout>
</template>
