import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { defineConfig, viteCssLayerPlugin } from '@vben/vite-config';

import ElementPlus from 'unplugin-element-plus/vite';

/** 从项目根目录读取后台 API 别名，仅提取指定键，不把数据库等配置暴露给浏览器。 */
function getAdminApiAlias(): string {
  let config: string;
  try {
    config = readFileSync(fileURLToPath(new URL('../../../../.env', import.meta.url)), 'utf8');
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') return 'adminapi';
    throw error;
  }
  const zzSection = config.match(/^\[ZZ\][ \t]*\r?$([\s\S]*?)(?=^\[|$(?![\s\S]))/im)?.[1] ?? '';
  const value = zzSection.match(/^[ \t]*ADMIN_API[ \t]*=([^\r\n]*)/im)?.[1];
  if (value === undefined) return 'adminapi';
  const alias = value.replace(/[ \t]*[;#].*$/, '').trim().replace(/^(['"])(.*)\1$/, '$2');
  if (!/^[A-Za-z0-9]{2,32}$/.test(alias)) {
    throw new Error('根目录 .env 的 ADMIN_API 只能包含 2–32 位字母或数字');
  }
  return alias;
}

/**
 * 解析 Tiptap 底层 ProseMirror 包的唯一 ESM 入口。
 *
 * 锁文件里 prosemirror-model（1.25.11/1.25.12）与 prosemirror-transform（1.12.0/1.12.2）
 * 存在双副本，Tiptap 运行时检测到两份 prosemirror-model 会让列表等重建节点的命令直接抛
 * RangeError（旧加粗可用但无序列表失效）。这里以 @tiptap/pm 依赖的副本为准统一别名，
 * 避免依赖安装顺序导致同一类被加载两次。
 */
const pluginsRequire = createRequire(
  fileURLToPath(new URL('../../packages/effects/plugins/package.json', import.meta.url)),
);
/** 取 Prosemirror 包（无 exports 深层限制）的 import 入口绝对路径。 */
function resolveProseMirrorEsm(packageName: string): string {
  const pmRequire = createRequire(pluginsRequire.resolve('@tiptap/pm/model'));
  return pmRequire
    .resolve(packageName)
    .replace(/[/\\]dist[/\\]index\.cjs$/, `${path.sep}dist${path.sep}index.js`);
}

export default defineConfig(async ({ command }) => {
  // 仅开发代理需要读取服务端别名；生产包可以直接移动到其他后台目录。
  const apiAlias = command === 'serve' ? getAdminApiAlias() : 'adminapi';
  return {
    application: {},
    vite: {
      resolve: {
        alias: [
          // Tiptap 与所有 prosemirror-* 必须共用同一份 model/transform，否则节点、步骤类型跨副本判断失败
          { find: /^prosemirror-model$/, replacement: resolveProseMirrorEsm('prosemirror-model') },
          { find: /^prosemirror-transform$/, replacement: resolveProseMirrorEsm('prosemirror-transform') },
        ],
      },
      plugins: [
        // element-plus 的 css 包进 @layer el，使 Tailwind 工具类可覆盖组件样式
        viteCssLayerPlugin({ layerName: 'el', packageName: 'element-plus' }),
        ElementPlus({ format: 'esm' }),
      ],
      server: {
        proxy: {
          // 本地开发代理：/api/* → 后端 adminapi 应用（ThinkPHP 多应用，路径改写后
          // pathinfo 形如 /adminapi/auth/login）。changeOrigin 保证 token 的 domain claim
          // 与 cookie 落在目标域名上，前后端同源无需CORS
          '/api': {
            changeOrigin: true,
            rewrite: (path) => path.replace(/^\/api/, `/${apiAlias}`),
            target: 'http://shop.cn',
            ws: true,
          },
          // 旧后台静态资源（FontAwesome 图标/默认头像等）仍存放在主站 public/static，
          // 开发环境代理过去共用一份，生产部署时随前端域名一并代理或复制
          '/static': {
            changeOrigin: true,
            target: 'http://shop.cn',
          },
          // 上传文件（storage/ 开头的商品封面、支付图标、头像等）存主站 public/storage，
          // 开发服务器没有这些文件，必须代理到 PHP 服务，否则表单预览与列表缩略图 404
          '/storage': {
            changeOrigin: true,
            target: 'http://shop.cn',
          },
        },
      },
    },
  };
});
