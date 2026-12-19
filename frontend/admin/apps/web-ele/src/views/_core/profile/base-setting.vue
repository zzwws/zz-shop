<script setup lang="ts">
import type { VbenFormSchema } from '#/adapter/form';

import { computed, markRaw, onMounted, ref } from 'vue';

import { ProfileBaseSetting } from '@vben/common-ui';

import { ElMessage } from 'element-plus';

import { getUserInfoApi, saveProfileApi } from '#/api';
import { useAuthStore } from '#/store';
import UploadField from '#/views/system/management/upload-field.vue';

const authStore = useAuthStore();
const profileBaseSettingRef = ref();

/** 后端返回的用户信息（含head_img通用相对路径） */
const profile = ref<Record<string, any>>({});

const formSchema = computed((): VbenFormSchema[] => {
  return [
    {
      component: 'Input',
      componentProps: { disabled: true },
      fieldName: 'username',
      label: '用户名',
    },
    {
      component: 'Input',
      componentProps: { disabled: true },
      fieldName: 'realName',
      label: '昵称',
    },
    {
      // 头像改为可上传字段：文件统一存 storage/avatar，后端 info() 同步清理旧头像
      component: markRaw(UploadField),
      componentProps: { folder: 'avatar' },
      fieldName: 'head_img',
      label: '头像',
    },
    {
      component: 'Input',
      componentProps: { placeholder: '请输入手机号' },
      fieldName: 'phone',
      label: '手机号',
    },
    {
      component: 'Input',
      componentProps: { placeholder: '请输入邮箱' },
      fieldName: 'email',
      label: '邮箱',
    },
  ];
});

/** 回显当前资料；保存后刷新会话中的头像与表单路径。 */
async function loadProfile(refreshSession = false) {
  const data = (await (refreshSession ? authStore.fetchUserInfo() : getUserInfoApi())) as Record<string, any>;
  profile.value = data;
  profileBaseSettingRef.value?.getFormApi().setValues({ ...data, realName: data.realName || data.username });
}

onMounted(() => loadProfile());

/**
 * 保存基本资料：头像随表单提交（head_img为通用相对路径），旧头像由后端清理
 */
async function handleSubmit(values: Record<string, any>) {
  try {
    await saveProfileApi({
      email: values.email ?? '',
      head_img: values.head_img ?? profile.value.head_img ?? '',
      phone: values.phone ?? '',
    });
    ElMessage.success('修改成功');
  } catch (error: any) {
    // 业务错误已由全局拦截器toast，此处兜底本地异常
    ElMessage.error(error?.message || '修改失败，请稍后重试');
    return;
  }
  await loadProfile(true).catch(() => {});
}
</script>
<template>
  <ProfileBaseSetting
    ref="profileBaseSettingRef"
    :form-schema="formSchema"
    :show-default-actions="true"
    @submit="handleSubmit"
  />
</template>
