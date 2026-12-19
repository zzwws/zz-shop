<div align="center">

<a href="./"><img src="./public/favicon.ico" width="104" height="104" alt="至尊云店铺"></a>

# 至尊云店铺

基于 ThinkPHP 8 与 Vue 3 的自动发卡与店铺系统。<br>
卡密自动发货、多规格商品、会员等级、易支付、推广返佣、工单售后，安装向导开箱即用。

[后台前端说明](frontend/admin/README.md) · [商城前台说明](frontend/web/README.md) · [开发指引](CLAUDE.md)

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?style=for-the-badge&labelColor=444)
![MySQL](https://img.shields.io/badge/MYSQL-5.7%2B-4479A1?style=for-the-badge&labelColor=444)
![Vue](https://img.shields.io/badge/VUE-3-42B883?style=for-the-badge&labelColor=444)
![ThinkPHP](https://img.shields.io/badge/THINKPHP-8-3670A0?style=for-the-badge&labelColor=444)

[功能一览](#功能一览) · [安装](#安装) · [更新记录](#更新记录) · [升级](#升级) · [二次开发](#二次开发)

</div>

## 法律声明

> 本商城程序基于 MIT 协议开源，并且完全免费。该程序的初衷是为开发者提供学习和研究的机会。未取得合法资质，严禁将本程序用于任何商业用途，尤其是禁止利用本程序搭建平台进行商品销售。
>
> 用户在使用或学习本程序时，必须严格遵守法律法规。我们提倡依法行事，尊重法律，坚守法律，避免对社会产生不良影响。
>
> 使用本程序即表示您已充分理解并同意本法律声明的所有内容。

## 功能一览

- **商品与发货**：卡密自动发货（旧卡先发、随机、新卡先发三种取卡顺序）、手动发货（可开启「付款即发货」并配置发货内容）、多规格 SKU、卡密预选（买家自选卡号，仅限单件购买，可设置预选加价）、批发价档位、限时秒杀、会员等级独立价（可按商品关闭）、优惠券、限购/起购/单次上限、仅会员购买、自定义购买字段（最多 10 个，支持单行文本、多行文本、下拉选项、数字）、游客购买开关、商品分类、搜索、推荐、支付后邮件发货通知。
- **价格与会员**：游客价与会员价分开设置，支持规格独立定价、等级价和按数量设置批发价；会员根据累计充值匹配等级，各等级可设置折扣和推广佣金比例。
- **支付与财务**：易支付协议在线支付（签名校验、回调验签与金额校验）、余额支付、余额充值、充值记录、余额流水；提现可设置最低金额与手续费，支持密码与动态码校验，后台审核通过或驳回退款；后台支持订单退款。
- **推广分成**：会员注册可绑定邀请码建立上下级，订单完成后按推广人等级佣金比例结算返佣，提供推广数据与返佣记录。
- **售后与服务**：工单创建、回复、关闭；站内消息与已读管理；会员卡密库查看、订单导出及相关文件下载。
- **账号安全**：后台支持登录限流、账号锁定、图形验证码、IP 白名单、单点登录与令牌续期；会员支持会话管理、远程下线和验证器动态码（TOTP）；店铺可开启下单图形验证码。
- **后台管理**：商品、分类、卡密（添加、导入、导出、查看文件、锁定）、订单（详情、发货、退款、关闭、导出）、会员（编辑、余额调整、状态）、优惠券（管理与发放）、会员等级、支付方式、充值、提现、工单、站内消息、余额流水与店铺配置；管理员、角色、部门、岗位、菜单与权限节点管理；系统配置、公告、日志、IP 管理、文件上传与下载；管理员站内通知与版本信息展示。
- **界面**：商城前台提供 `cloud`（云上玻璃）和 `plain`（简约清爽）两套主题，均可在后台切换和设置强调色；`cloud` 额外支持亮暗切换与自定义首页标语。管理后台基于 Vue Vben Admin 与 Element Plus。
- **基础设施**：安装向导、自定义后台目录与 API 别名、定时任务（同步执行，无需队列）；文件存储支持本地、七牛云、腾讯云 COS、阿里云 OSS；CDN 设置支持七牛云、腾讯云、阿里云；邮件通过 SMTP 发送（找回密码验证码、发货通知），并内置阿里云短信发送接口。

## 安装

### 安装向导

| 项目 | 要求 |
| --- | --- |
| PHP | 8.1 及以上（推荐 8.2） |
| MySQL | 5.7 及以上（8.0 及以上亦可） |
| PHP 扩展 | `pdo`、`pdo_mysql`、`mbstring`、`ctype`、`json`、`curl`、`date`、`openssl`、`gd`、`zip`、`bcmath`、`session` |
| 可选扩展 | `redis`（选择 Redis 缓存时需要） |
| Web 服务器 | Nginx 或 Apache；运行目录指向 `public/`，必须配置 ThinkPHP 伪静态 |
| 可写目录 | `config/`、`runtime/`、`public/`、`install/`、项目根目录 |

1. 在项目根目录执行 `composer install`。
2. 运行目录指向 `public/`，必须配置 ThinkPHP 伪静态。
3. 打开网站首页进入安装向导，依次完成环境检查 → 数据库与缓存驱动 → 管理员账号与后台地址 → 安装完成。
4. 安装器会导入 `install/install.sql`、写入管理员账号和根目录 `.env`，并生成安装锁 `install/install.lock`。安装完成后安装器入口自动关闭。
5. 后台地址为安装时设置的后台入口（默认 `/admin/`）。

`install/install.sql` 是安装向导使用的完整数据库结构，单独导入该文件不能替代安装向导。

### `.env` 配置说明

| 配置段 / 键 | 说明 |
| --- | --- |
| `[DATABASE]` | 数据库类型、地址、库名、账号、密码、端口、字符集、表前缀 |
| `[CACHE] DRIVER` | 默认缓存驱动，`file` 或 `redis`（Redis 需安装 PHP 扩展） |
| `[ZZ] CAPTCHA` | 后台登录图形验证码开关 |
| `[ZZ] SINGLE_LOGIN` | 单点登录开关，默认开启，同一账号仅一处登录 |
| `[ZZ] RENEW_EXPIRES_DAYS` | 登录令牌滑动续期天数，默认 7 天 |
| `[ZZ] ADMIN_API` | 后台接口别名，默认 `adminapi`，需与后台部署目录对应 |

安装向导在未安装状态下直接开放，不需要预配置任何凭证。若不希望安装期间被公网访问，请在 Web 服务器或网络层临时限制来源（例如只放行自己的 IP），安装完成生成 `install/install.lock` 后安装器入口自动关闭。

### 后台访问路径

默认后台入口 `/admin/` 使用 `/adminapi` 接口；若安装时选用 `/manage/`，则接口为 `/manage`。安装器会同步设置 `[ZZ] ADMIN_API`。手动迁移时也要同步修改该配置和站点后台入口，并避免与 `adminapi`、`api`、`index`、`install`、`static` 等保留路径或现有目录冲突。Web 服务器应优先提供静态文件和目录首页，未命中的接口请求交给 ThinkPHP。

## 二次开发

### 目录结构

- `app/api`：商城前台接口（商品、订单、支付、会员中心等）。
- `app/adminapi`：管理后台接口（店铺管理与系统管理）。
- `app/index`：商城页面入口与主题装配。
- `app/common`：模型、业务服务与公共能力，前后台共用（订单、支付、退款、会员、优惠券、提现、工单、会话、验证码等）。
- `frontend/admin`：后台前端工作区，实际应用位于 `apps/web-ele`。
- `frontend/web`：商城前台主题源码，构建产物输出到 `public/static/web/themes/{主题名}/`。
- `install`：安装程序与完整安装 SQL `install.sql`。

### 本地开发

以下命令分别在独立终端中从仓库根目录执行。前端使用 Node.js `^22.18.0` 或 `^24.12.0`，项目指定 `pnpm@11.16.0`。

**后端**：也可使用已配置好的本地站点；PHP 内置服务仅用于开发。

```bash
composer install
php -S 127.0.0.1:8000 -t public public/router.php
```

**管理后台**（默认端口 5777）：

```bash
cd frontend/admin
pnpm install
pnpm dev
```

开发代理默认指向 `http://shop.cn`，`/api` 根据根目录 `.env` 的 `[ZZ] ADMIN_API` 转发到后台接口。使用其他后端地址时，修改 `frontend/admin/apps/web-ele/vite.config.ts` 中的代理目标并重启。后台的类型检查、代码检查与单元测试分别使用 `pnpm check:type`、`pnpm lint`、`pnpm test:unit`。

**商城前台**（默认调试 `cloud` 主题）：

```bash
cd frontend/web
pnpm install
pnpm dev
```

访问终端输出的 Vite 地址。后端默认是 `http://shop.cn`；可在 `frontend/web/.env.local` 设置 `VITE_BACKEND_URL` 和 `VITE_SHOP_THEME`，修改后重启。主题生产构建使用 `pnpm build`，只构建指定主题可用 `pnpm build cloud`。

### 常用命令

```bash
php think cron        # 每分钟定时任务（系统计划任务每分钟执行一次：关单 + 0 点清理未使用上传）
php think cron sync   # 仅执行每分钟任务（关闭超时未支付订单）
php think cron daily  # 仅执行每日任务（清理超期未使用上传）
php think rsa:gen     # 生成登录传输加密的 RSA 密钥对
```
## 交流与反馈

- QQ 群：105122659
- 问题反馈：[GitHub Issues](https://github.com/zzwws/zz-shop/issues)

## 开源协议

本项目基于 ThinkPHP 8 构建，ThinkPHP 遵循 Apache-2.0 协议（见 [LICENSE.txt](LICENSE.txt)）；管理后台基于 Vue Vben Admin（MIT，见 [frontend/admin/LICENSE](frontend/admin/LICENSE)），其余第三方依赖遵循各自的开源协议。
