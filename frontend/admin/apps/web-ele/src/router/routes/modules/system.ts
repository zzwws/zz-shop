import type { RouteRecordRaw } from 'vue-router';

/**
 * 系统管理路由模块
 *
 * 全部业务页面复用 views/system/management/index.vue（SystemManagement），
 * 由 meta.resource 决定渲染的模块（用户/角色/部门/岗位/菜单/节点/配置/日志/
 * IP白名单/上传）。路由入口由 access.ts 按后台权限节点过滤，
 * 页面内按钮级权限经 hasNode 判断，接口仍由服务端单独校验。
 */
const routes: RouteRecordRaw[] = [
  {
    meta: {
      icon: 'lucide:settings-2',
      order: 100,
      title: 'system.navigation',
    },
    name: 'System',
    path: '/system',
    children: [
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:users', resource: 'user', title: 'system.users' },
        name: 'SystemUser',
        path: 'user',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:user-cog', resource: 'role', title: 'system.roles' },
        name: 'SystemRole',
        path: 'role',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:building-2', resource: 'dept', title: 'system.departments' },
        name: 'SystemDept',
        path: 'dept',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:id-card', resource: 'post', title: 'system.positions' },
        name: 'SystemPost',
        path: 'post',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:list-tree', resource: 'menu', title: 'system.menus' },
        name: 'SystemMenu',
        path: 'menu',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:network', resource: 'node', title: 'system.nodes' },
        name: 'SystemNode',
        path: 'node',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:settings', resource: 'config', title: 'system.configuration' },
        name: 'SystemConfig',
        path: 'config',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:scroll-text', resource: 'log', title: 'system.logs' },
        name: 'SystemLog',
        path: 'log',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:shield-check', resource: 'ip', title: 'system.ipAllowlist' },
        name: 'SystemIp',
        path: 'ip',
      },
      {
        component: () => import('#/views/system/management/index.vue'),
        meta: { icon: 'lucide:folder-up', resource: 'upload', title: 'system.uploads' },
        name: 'SystemUpload',
        path: 'upload',
      },
    ],
  },
];

export default routes;
