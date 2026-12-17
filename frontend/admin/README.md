# 后台管理前端

本目录是基于 Vue Vben Admin 的前端工作区，当前后台使用 `apps/web-ele`，以 Vue 3、TypeScript、Vite 和 Element Plus 开发，对接项目的 ThinkPHP `adminapi` 接口。

## 环境要求

- Node.js：`^22.18.0` 或 `^24.12.0`
- pnpm：11 或更高版本，项目指定 `pnpm@11.16.0`
- 本地开发需要运行并配置好项目后端，网站运行目录指向项目根目录下的 `public/`。

## 安装与开发

在本目录执行：

```bash
npm i -g corepack
pnpm install
pnpm dev
```

开发服务默认端口为 `5777`。也可以使用 `pnpm dev:ele` 启动的工作区应用。

开发环境的 `/api` 和 `/static` 请求代理至 `http://域名`，请确保本机能访问该地址；如后端地址不同，在 `apps/web-ele/vite.config.ts` 中调整代理目标。`/api` 会被改写为后端接口路径：默认是 `/adminapi`，也可以读取项目根目录 `.env` 的 `[ZZ] ADMIN_API` 配置。修改该配置后需要重启开发服务。开发环境默认不启用 Mock。

## 构建与部署

```bash
pnpm build
```

构建结果位于 `apps/web-ele/dist/`，同时生成压缩包。将 `dist` 内的文件部署到后端的 `public/admin/`，并确保服务器优先提供静态文件和目录首页，未命中的接口请求交给 ThinkPHP。

生产包使用相对资源路径和 Hash 路由，不读取后端 `.env`。默认后台目录 `admin` 对应 `/adminapi`；自定义后台目录时，目录名需与 `.env` 中的 `ADMIN_API` 一致，并同步调整站点首页的后台入口链接。历史静态资源仍从主站 `/static/` 加载。

## 常用检查

```bash
pnpm check:type   # 工作区类型检查
pnpm lint         # 代码检查
pnpm test:unit    # 单元测试
```

具体脚本以本目录和 `apps/web-ele` 的 `package.json` 为准。上游项目及许可证信息见 [Vue Vben Admin](https://github.com/vbenjs/vue-vben-admin) 和本目录的 [LICENSE](./LICENSE)。
