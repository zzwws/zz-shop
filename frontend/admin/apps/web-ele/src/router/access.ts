import type { GenerateMenuAndRoutesOptions } from '@vben/types';

import { generateAccessible } from '@vben/access';
import { useAccessStore } from '@vben/stores';
import { requestClient } from '#/api/request';
import { resolveConfiguredIcon } from '#/utils/configured-icon';

/** 按后台签发的节点码过滤静态系统路由，服务端仍独立校验每个请求。 */
async function generateAccess(options: GenerateMenuAndRoutesOptions) {
  const codes = new Set(useAccessStore().accessCodes);
  let icons: Record<string, string> = {};
  try {
    icons = await requestClient.get<Record<string, string>>('/auth/navigation');
  } catch {
    // 图标接口不可用时继续使用静态路由默认图标，不影响登录和权限。
  }
  /** 已配置图标优先，未知图标保留路由自身的默认图标。 */
  const iconOrDefault = (icon: string | undefined, fallback: unknown) =>
    resolveConfiguredIcon(icon, String(fallback ?? 'lucide:circle'));
  const routes = options.routes
    .map((route) => {
      if (String(route.name).startsWith('Shop')) {
        return {
          ...route,
          children: (route.children ?? []).filter((child) => codes.has(String(child.meta?.authNode ?? ''))),
        } as typeof route;
      }
      if (route.name !== 'System') return route;
      return {
        ...route,
        meta: { ...route.meta, icon: iconOrDefault(icons._parent, route.meta?.icon) as string },
        children: (route.children ?? []).filter((child) => {
          const resource = String(child.meta?.resource ?? '');
          const action = resource === 'config' ? 'edit' : 'index';
          return codes.has(`system.${resource}/${action}`);
        }).map((child) => {
          const resource = String(child.meta?.resource ?? '');
          const action = resource === 'config' ? 'edit' : 'index';
          return { ...child, meta: { ...child.meta, icon: iconOrDefault(icons[`system.${resource}/${action}`], child.meta?.icon) as string } } as typeof child;
        }),
      } as typeof route;
    })
    .filter((route) => (route.name !== 'System' && !String(route.name).startsWith('Shop')) || route.children?.length);

  return generateAccessible('frontend', { ...options, routes });
}

export { generateAccess };
