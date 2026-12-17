# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## 开发与验证

除非另有说明，命令从仓库根目录执行。PHP 依赖以 `composer.json` 和锁文件为准：当前为 ThinkPHP 8 / Think ORM 4，README 推荐 PHP 8.2。MySQL 为必需，Redis 和 Swoole 为可选；README 中 ThinkPHP 6 / PHP 7.4 的配置不是当前依赖。

- 安装依赖：`composer install`。生产站点以 `public/` 为 Web 根目录，先处理静态文件和目录首页，未命中的接口请求转发到 ThinkPHP。首次访问启动安装器；手动安装时导入 `install/install.sql`，在根目录 `.env` 的 `[DATABASE]` 配置连接及表前缀。
- 本地 PHP 服务：`php -S 127.0.0.1:8000 -t public public/router.php`。联调新后台时，如未使用默认后端站点，需将 Vite 的 `/api` 和 `/static` 代理目标指向正在运行的 PHP 服务。
- PHP 单文件语法检查：`php -l app/api/controller/Order.php`。项目未配置 PHP 单元测试入口；`update_data/` 里的冒烟脚本不是统一测试套件，部分会写库或依赖本机环境，先读脚本，只对隔离测试环境运行。
- 定时任务：`php think cron`。需要异步队列时，驱动看 `config/queue.php`，工作进程用 `php think queue:work`，开发调试可用 `php think queue:listen`。

### 新后台：`frontend/admin/`

使用 Node `^22.18.0 || ^24.12.0`，项目指定 `pnpm@11.16.0`。从 `frontend/admin/` 执行：

```bash
pnpm install
pnpm dev:ele          # 启动实际后台应用，默认端口 5777
pnpm build:ele        # 构建 apps/web-ele/dist/
pnpm check:type       # 工作区类型检查
pnpm lint             # 工作区代码检查
pnpm test:unit        # Vitest 单元测试
pnpm test:unit packages/@core/base/shared/src/utils/__tests__/cn.test.ts
```

将 `apps/web-ele/dist/` 的内容部署到 `public/admin/`，不要把生产产物当作源码编辑。后台使用相对资源路径和 Hash 路由。

### 店铺前台：`frontend/web/`

同样使用 `pnpm@11.16.0`；从 `frontend/web/` 执行 `pnpm install --frozen-lockfile`。`pnpm build` 构建所有主题，`pnpm build cloud` 只构建 `cloud`，`pnpm dev` 启动 Vite 开发服务器（默认 cloud 主题），后端地址和主题可通过 `VITE_BACKEND_URL`、`VITE_SHOP_THEME` 配置；`pnpm watch` 监听并重建生产主题产物。`pnpm format` 会原地格式化源码和构建脚本；该工程未配置独立 lint 或测试脚本。

## 架构与修改入口

- **ThinkPHP 多应用**：`public/index.php` 根据安装锁进入安装器或启动应用。默认应用 `index` 提供店铺页面，`app/api` 提供 `/api` 店铺接口，`app/adminapi` 提供管理接口；默认应用和后台应用别名由 `config/app.php` 配置。后台只维护 `app/adminapi` 和 `frontend/admin/apps/web-ele`，`update_data/` 中的旧后台备份不作为兼容目标。
- **后台部署路径是 API 契约的一部分**：开发时 `apps/web-ele/vite.config.ts` 将 `/api` 重写到根目录 `.env` 的 `[ZZ] ADMIN_API`（默认 `adminapi`），`/static` 也由后端提供。生产端 `src/utils/api-url.ts` 根据页面目录选择接口：`/admin/` 对应 `/adminapi`，如改为 `/manage/` 则请求 `/manage`。手动迁移时同步修改别名和站点后台入口，并让 Web 服务器将接口请求交给 ThinkPHP；别名不能与保留路由或其他现有目录冲突。
- **后台鉴权和前端权限分开**：`app/adminapi/middleware/Check.php` 校验请求路径、Bearer JWT 和 `控制器/方法` 权限节点（如 `system.user/index`）；免登录与免权限分别在 `app/adminapi/config/adminapi.php` 配置。`TokenService` 配合缓存处理单点登录和滑动续期，`RoleService` 计算权限。后台 `src/api/request.ts` 统一处理 `code`/`data`（成功码 `0`）及 `X-Token-Renew`；`src/router/guard.ts` 和 `access.ts` 根据节点生成可见菜单和路由，不代替服务端鉴权。店铺 `app/api/middleware/Check.php` 则只解析可选会员会话，需要登录的接口自行检查。
- **公共交易逻辑**：前后台控制器共用 `app/common/model` 和 `app/common/service`。交易链路从 `app/api/controller/Order.php` 的报价、下单和继续支付，到 `app/api/controller/Pay.php` 的网关通知，由 `ShopOrderService`、`ShopPayService` 等共享服务承接；后台订单和退款入口在 `app/adminapi/controller/shop/Order.php`。修改订单状态、支付或退款时一并核对共享服务和前后台调用方。
- **前台主题**：Vue 3 / Vue Router 源码位于 `frontend/web/src`，主题入口可覆盖公共组件。构建脚本扫描主题的 `config.json`，将它与 `bundle.js`、`bundle.css` 一起写入 `public/static/web/themes/{主题名}/`；后台读取已部署的主题声明，店铺配置决定使用哪个主题。

## 项目约定

- 数据库结构变更先维护根目录 `update.sql`，再同步 `install/install.sql`。日期时间用 `BIGINT` 存 Unix 秒；读取 ThinkPHP 自动时间戳字段 `create_time`、`update_time`、`add_time` 时不再套 `date()`；未使用 `cache` 的查询显式指定字段。
- `res_json`、`$this->success`、`$this->error` 放在 `try` 外。临时测试、调试脚本和备份放在 `update_data/`；不改 CSS、JS 的版本号。
