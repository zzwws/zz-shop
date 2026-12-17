<script lang="ts" setup>
import type { VbenFormSchema } from '#/adapter/form';

import { computed, markRaw, onMounted, ref } from 'vue';

import { AuthenticationLogin, z } from '@vben/common-ui';
import { $t } from '@vben/locales';

import { ElMessage } from 'element-plus';

import { getAuthConfigApi } from '#/api';
import { useAuthStore } from '#/store';

import CaptchaInput from './captcha-input.vue';

defineOptions({ name: 'Login' });

const authStore = useAuthStore();

/** 服务端验证码开关由登录配置接口下发。 */
const captchaEnabled = ref(false);
const configLoaded = ref(false);
const configError = ref(false);
const configLoading = ref(false);
const captchaSeed = ref(0);
const loginForm = ref<InstanceType<typeof AuthenticationLogin>>();

const formSchema = computed((): VbenFormSchema[] => {
  const schemas: VbenFormSchema[] = [
    {
      component: 'VbenInput',
      componentProps: {
        placeholder: $t('authentication.usernameTip'),
      },
      fieldName: 'username',
      label: $t('authentication.username'),
      rules: z.string().min(1, { message: $t('authentication.usernameTip') }),
    },
    {
      component: 'VbenInputPassword',
      componentProps: {
        placeholder: $t('authentication.password'),
      },
      fieldName: 'password',
      label: $t('authentication.password'),
      rules: z.string().min(1, { message: $t('authentication.passwordTip') }),
    },
  ];

  if (captchaEnabled.value) {
    // 服务端验证码开启：图形验证码必填（会话cookie关联，后端think-captcha校验）
    schemas.push({
      component: markRaw(CaptchaInput),
      componentProps: { key: captchaSeed.value },
      fieldName: 'captcha',
      label: $t('custom.captcha'),
      rules: z.string().min(1, { message: $t('custom.captchaTip') }),
    });
  }

  // 记住我：勾选后服务端按滑动续期签发（周期内访问自动续期），不勾固定1天到期重登
  schemas.push({
    component: 'VbenCheckbox',
    defaultValue: false,
    fieldName: 'keep_login',
    label: $t('custom.remember'),
    renderComponentContent: () => ({
      default: () => $t('custom.rememberTip'),
    }),
  });

  return schemas;
});

/** 登录配置必须读取成功才能确定验证码规则和 RSA 公钥，失败允许重试。 */
async function loadConfig() {
  configLoading.value = true;
  configError.value = false;
  try {
    const config = await getAuthConfigApi();
    captchaEnabled.value = config.captcha_enabled;
    configLoaded.value = true;
  } catch {
    configError.value = true;
  } finally {
    configLoading.value = false;
  }
}

onMounted(loadConfig);

/**
 * 登录提交：authLogin内部错误（加密未就绪/业务校验）统一在此提示，
 * 请求层错误已由全局拦截器toast，这里只做兜底避免未处理异常
 */
async function handleSubmit(values: Record<string, any>) {
  try {
    await authStore.authLogin(values);
  } catch (error: any) {
    // 正确验证码可能已被后端消费，即使密码错误也要重新生成。
    if (captchaEnabled.value) {
      captchaSeed.value++;
      await loginForm.value?.getFormApi().setFieldValue('captcha', '');
    }
    ElMessage.error(error?.message || $t('custom.loginFailed'));
  }
}
</script>

<template>
  <div v-if="!configLoaded" role="status" class="py-6 text-center">
    <p>{{ configError ? '登录配置加载失败，请检查网络后重试。' : '正在加载登录配置…' }}</p>
    <button v-if="configError" class="mt-3 text-primary" type="button" :disabled="configLoading" @click="loadConfig">重试</button>
  </div>
  <AuthenticationLogin
    v-else
    ref="loginForm"
    :form-schema="formSchema"
    :loading="authStore.loginLoading"
    :show-code-login="false"
    :show-forget-password="false"
    :show-qrcode-login="false"
    :show-register="false"
    :show-remember-me="false"
    :show-third-party-login="false"
    @submit="handleSubmit"
  />
</template>
