import type { RouteRecordRaw } from 'vue-router';

import { $t } from '#/locales';

/**
 * 框架级路由：vben演示菜单（项目/文档/组件预览/关于）已随新后台启用移除，
 * 仅保留个人中心（用户下拉菜单入口跳转 name=Profile）
 */
const routes: RouteRecordRaw[] = [
  {
    name: 'Profile',
    path: '/profile',
    component: () => import('#/views/_core/profile/index.vue'),
    meta: {
      icon: 'lucide:user',
      hideInMenu: true,
      title: $t('page.auth.profile'),
    },
  },
];

export default routes;
