import {
  appCopyrightPreferences,
  defineOverridesPreferences,
} from '@vben/preferences';

/**
 * @description 项目配置文件
 * 只需要覆盖项目中的一部分配置，不需要的配置不用覆盖，会自动使用默认配置
 * !!! 更改配置后请清空缓存，否则可能不生效
 */
export const overridesPreferences = defineOverridesPreferences({
  // overrides
  app: {
    name: import.meta.env.VITE_APP_TITLE,
    // 开启token无感刷新：登录固定1天/记住我7天（服务端TokenService），到期401时经
    // /auth/refresh（cookie会话）换新token重试，失败才弹重新登录
    enableRefreshToken: true,
  },
  copyright: appCopyrightPreferences,
  // 只设置初始主题，用户已保存的偏好仍然优先。
  theme: { mode: 'light' },
});
