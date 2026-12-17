<script setup lang="ts">
import type { VbenFormSchema } from '#/adapter/form';

import { computed, onMounted, ref } from 'vue';

import { ProfileBaseSetting } from '@vben/common-ui';

import { ElMessage } from 'element-plus';

import { getUserInfoApi, saveProfileApi } from '#/api';

const profileBaseSettingRef = ref();

/** 后端返回的用户信息（含head_img通用相对路径，提交时原样回传） */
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
      component: 'Input',
      componentProps: { disabled: true },
      fieldName: 'avatar',
      label: '头像地址',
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

onMounted(async () => {
  const data = (await getUserInfoApi()) as Record<string, any>;
  profile.value = data;
  profileBaseSettingRef.value
    .getFormApi()
    .setValues({ ...data, realName: data.realName || data.username });
});

/**
 * 保存基本资料：仅手机号/邮箱可改（头像走素材库上传，后续接入），head_img原样回传不变更
 */
async function handleSubmit(values: Record<string, any>) {
  try {
    await saveProfileApi({
      email: values.email ?? '',
      head_img: profile.value.head_img || '',
      phone: values.phone ?? '',
    });
    ElMessage.success('修改成功');
  } catch (error: any) {
    // 业务错误已由全局拦截器toast，此处兜底本地异常
    ElMessage.error(error?.message || '修改失败，请稍后重试');
  }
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
