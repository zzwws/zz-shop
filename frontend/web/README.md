# 商城前端

本目录是至尊云店铺的 Vue 3 前台源码工程，使用 Vue Router 和 Vite，按主题分别构建，对接 ThinkPHP `/api` 接口。

## 环境要求

- Node.js：22.18.0 或更高版本（与后台开发环境保持一致）
- pnpm：项目指定 `pnpm@11.16.0`，可通过 Corepack 使用
- 运行商城需要配置好项目后端，网站运行目录指向项目根目录下的 `public/`。

## 安装与开发

在本目录执行：

```bash
npm i -g corepack
pnpm install
pnpm dev
```

`pnpm dev` 启动 Vite 开发服务器，访问终端输出的本地地址；修改源码后自动热更新。默认使用 `cloud` 主题，`/api`、`/static` 和 `/upload` 代理到 `http://shop.cn`，需要先启动并配置好后端。若地址或主题不同，可在 `frontend/web/.env.local` 中设置 `VITE_BACKEND_URL=http://127.0.0.1:8000` 和 `VITE_SHOP_THEME=plain`，修改后重启开发服务。按 `Ctrl+C` 停止。`pnpm watch` 仍可监听并重建生产主题产物。

## 构建与部署

```bash
pnpm build             # 构建所有主题
pnpm build cloud       # 只构建指定主题
```

构建结果直接写入 `public/static/web/themes/{主题名}/`，包含 `bundle.js`、`bundle.css` 和主题 `config.json`。部署时同步对应主题目录；线上运行只需构建产物，无需安装 Node.js。后台店铺配置中可选择已安装的主题。

## 主题开发

```bash
pnpm new-theme my-theme "主题标题" "主题描述"
pnpm build my-theme
```

脚手架以 `src/themes/plain` 为起点创建主题。主题配置和样式位于 `src/themes/{主题名}/`；可通过主题入口覆盖公共组件。具体脚本以本目录 `package.json` 为准。

## 代码格式

```bash
pnpm format
```

此命令会直接格式化并修改 `src`、`scripts` 和 `vite.base.mjs` 中的文件。
