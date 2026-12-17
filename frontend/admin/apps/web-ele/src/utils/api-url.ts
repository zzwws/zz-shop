/** 生产环境按页面部署目录确定接口别名，开发环境使用 Vite 代理。 */
export function getApiUrl(): string {
  if (import.meta.env.DEV) return '/api';

  // 后台位于站点根目录下的独立目录，默认目录沿用历史接口别名。
  const directory = window.location.pathname.split('/').filter(Boolean)[0] || 'admin';
  return `/${directory === 'admin' ? 'adminapi' : directory}`;
}
