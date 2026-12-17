<script setup lang="ts">
import type { VbenFormSchema } from '#/adapter/form';

import { computed } from 'vue';

import { ProfilePasswordSetting, z } from '@vben/common-ui';

import { ElMessage } from 'element-plus';

import { changePasswordApi } from '#/api';
import { useAuthStore } from '#/store';

const authStore = useAuthStore();

const formSchema = computed((): VbenFormSchema[] => {
  return [
    {
      fieldName: 'oldPassword',
      label: '旧密码',
      component: 'VbenInputPassword',
      componentProps: {
        placeholder: '请输入旧密码',
      },
    },
    {
      fieldName: 'newPassword',
      label: '新密码',
      component: 'VbenInputPassword',
      componentProps: {
        passwordStrength: true,
        placeholder: '请输入新密码',
      },
    },
    {
      fieldName: 'confirmPassword',
      label: '确认密码',
      component: 'VbenInputPassword',
      componentProps: {
        passwordStrength: true,
        placeholder: '请再次输入新密码',
      },
      dependencies: {
        rules(values) {
          const { newPassword } = values;
          return z
            .string({ error: '请再次输入新密码' })
            .min(1, { message: '请再次输入新密码' })
            .refine((value) => value === newPassword, {
              message: '两次输入的密码不一致',
            });
        },
        triggerFields: ['newPassword'],
      },
    },
  ];
});

/**
 * 修改密码提交：三个字段经RSA加密提交（服务端仅收密文）；成功即服务端吊销全部旧会话，
 * 本端登出回登录页用新密码重登
 */
async function handleSubmit(values: Record<string, any>) {
  try {
    await changePasswordApi({
      new_password: values.newPassword,
      old_password: values.oldPassword,
      password_again: values.confirmPassword,
    });
    ElMessage.success('密码修改成功，请重新登录');
    await authStore.logout(false);
  } catch (error: any) {
    // 业务错误已由全局拦截器toast，此处兜底本地异常（如加密未就绪）
    ElMessage.error(error?.message || '修改失败，请稍后重试');
  }
}
</script>
<template>
  <ProfilePasswordSetting
    class="w-1/3"
    :form-schema="formSchema"
    @submit="handleSubmit"
  />
</template>
