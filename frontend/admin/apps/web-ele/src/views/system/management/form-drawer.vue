<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 系统管理通用新增/编辑抽屉（由 management.vue 通过 connectedComponent 挂载）
 *
 * 抽屉只负责 UI 与校验编排：
 * - schema/回显值/联动镜像对象/提交回调均由调用方按模块配置（modules.ts）组装后经 setData 传入
 * - 表单值实时镜像到调用方传入的 state 对象，供联动组件（岗位按部门过滤、节点树按部门加载）读取
 * - 提交失败（全局拦截器已弹出错误）时解锁并保持抽屉打开，避免填写内容丢失
 */
import { watch } from 'vue';
import { preferences } from '@vben/preferences';

import type { Recordable } from '@vben/types';

import { useVbenDrawer } from '@vben/common-ui';

import { ElMessage } from 'element-plus';

import { useVbenForm } from '#/adapter/form';

/** 打开抽屉时传入的载荷 */
interface DrawerPayload {
  /** 标题 */
  title: string;
  getTitle: () => string;
  getSchema: () => Record<string, any>[];
  /** 表单 schema（按模块配置生成） */
  schema: Record<string, any>[];
  /** 回显初始值 */
  initialValues: Recordable<any>;
  /** 表单值镜像对象（调用方创建，schema 里的联动组件持同一引用） */
  state: Recordable<any>;
  /** 需异步就绪的组件写入 state 的标记键（如节点树 nodeTreeReady） */
  readyKey?: string;
  /** 跨字段校验（返回 true 通过，返回文案则提示并阻止提交；可异步，如需二次确认） */
  validate?: (values: Recordable<any>) => Promise<string | true> | string | true;
  /** 提交回调（内部抛错由全局拦截器提示） */
  onConfirm: (values: Recordable<any>) => Promise<void>;
}

let initializing = false;

const [Form, formApi] = useVbenForm({
  commonConfig: {
    componentProps: { class: 'w-full' },
  },
  handleValuesChange: (values: Recordable<any>) => {
    const payload = drawerApi.getData();
    if (payload && !initializing) {
      Object.assign(payload.state, values);
    }
  },
  showDefaultActions: false,
  wrapperClass: 'grid-cols-1',
});

const [Drawer, drawerApi] = useVbenDrawer<DrawerPayload>({
  footer: true,
  onConfirm,
  onOpenChange(open) {
    if (open) {
      init();
    } else {
      formApi.setState({ schema: [] });
    }
  },
});

/** 只更新展示文案，保留抽屉内已填写的值与联动状态。 */
watch(() => preferences.app.locale, () => {
  const payload = drawerApi.getData();
  if (!payload) return;
  void formApi.updateSchema(payload.getSchema() as never[]);
  drawerApi.setState({ title: payload.getTitle() });
});

/** 打开时按载荷初始化表单 */
async function init() {
  const payload = drawerApi.getData();
  if (!payload) {
    return;
  }
  initializing = true;
  // 先挂载空表单，重置旧值后再加载 schema，避免旧组件持有上一次的授权状态。
  await formApi.setState({ schema: [] });
  await formApi.resetForm();
  Object.assign(payload.state, payload.initialValues ?? {});
  await formApi.setState({ schema: payload.schema as never[] });
  await formApi.setValues(payload.initialValues ?? {});
  drawerApi.setState({ title: payload.title });
  initializing = false;
}

/** 确认提交：先校验，再交由模块提交回调 */
async function onConfirm() {
  const payload = drawerApi.getData();
  if (!payload) {
    return;
  }
  const { valid } = await formApi.validate();
  if (!valid) {
    return;
  }
  // 跨字段校验（如密码两次一致、角色/部门二选一、覆盖授权二次确认）
  const values = await formApi.getValues();
  if (payload.validate) {
    const result = await payload.validate(values);
    if (result !== true) {
      if (result) {
        ElMessage.warning(result);
      }
      return;
    }
  }
  // 节点树等异步组件未就绪时禁止保存（防止网络延迟时误清空授权）
  if (payload.readyKey && payload.state[payload.readyKey] !== true) {
    ElMessage.warning($t('system.dataIsStillLoadingPleaseWaitBeforeSaving'));
    return;
  }
  drawerApi.lock();
  try {
    await payload.onConfirm(values);
    drawerApi.close();
  } catch {
    // 提交失败：全局拦截器已提示，保持抽屉打开便于修改后重试
  } finally {
    drawerApi.lock(false);
  }
}

defineExpose({ drawerApi });
</script>

<template>
  <Drawer class="w-[520px]">
    <Form />
  </Drawer>
</template>
