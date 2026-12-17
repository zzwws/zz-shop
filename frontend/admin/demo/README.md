# demo 目录说明

本目录存放 [vue-vben-admin](https://github.com/vbenjs/vue-vben-admin)（v5.8.0）官方的**文档站与演示应用**，作为本项目前端（`apps/web-ele`）开发时的参考资料与组件用法示例，不参与业务构建。

## 目录结构

```
demo/
├── docs/        # @vben/docs —— VitePress 文档站
└── playground/  # @vben/playground —— 官方功能演示应用
```

### docs/（文档站）

- `.vitepress/`：VitePress 配置（`config/` 中英双语站点配置）、主题（`theme/`）、组件示例预览插件（`plugins/demo-preview.ts`）、构建脚本（`build/`）
- `src/guide/`：框架使用指南（入门、深入、项目规范、Vite/Tailwind/测试等）
- `src/components/`：vben 封装组件的文档（`vben-form`、`vben-modal`、`vben-drawer`、`vben-vxe-table`、`vben-tiptap` 等 common-ui 系列）
- `src/demos/`：上述组件文档内嵌示例的源码，与文档一一对应

### playground/（演示应用）

完整的 Vue 3 单页应用，演示框架各能力开箱即用的效果：

- `src/views/demos/`：功能演示页（权限验证 access、表单数组 form-array、嵌套路由 nested、徽标、面包屑等）
- `src/views/examples/`：组件用法示例（弹窗 modal、抽屉 drawer、vxe-table 表格、富文本 tiptap、裁剪器 cropper、验证码 captcha 等）
- `src/api/`、`src/store/`、`src/router/`：对接 mock 后端的完整数据流示例
- `__tests__/`：Playwright e2e 测试（`playwright.config.ts`）

## 运行方式（当前不可直接运行）

> 把当前应用目录迁移到 `/` 下，或者把 workspace 通配改为 `demo/docs`、`demo/playground` ，然后重新 `pnpm install`（ playground 的 `/api` 代理指向 `apps/backend-mock`，需一并启动）。
