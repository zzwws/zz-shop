<script lang="ts" setup>
import { onMounted, ref } from 'vue';

import { ElInput } from 'element-plus';

import { $t } from '#/locales';

import { getApiUrl } from '#/utils/api-url';

/**
 * 图形验证码输入（服务端 think-captcha，值存session经cookie关联）：
 * 图片走 /auth/captcha 接口，点击刷新（随机seed防缓存），刷新后清空已输内容
 */
const model = defineModel<string>({ default: '' });

const apiURL = getApiUrl();

const seed = ref(Date.now());

const captchaSrc = `${apiURL}/auth/captcha`;

/** 图片刷新时清空旧答案，避免验证码被服务端消费后继续提交旧值。 */
function refresh() {
  seed.value = Date.now();
  model.value = '';
}

onMounted(refresh);
</script>
<template>
  <div class="flex w-full items-center gap-2">
    <ElInput v-model="model" :maxlength="4" :placeholder="$t('custom.captchaTip')" />
    <img
      :src="`${captchaSrc}?seed=${seed}`"
      :alt="$t('custom.captcha')"
      class="h-[38px] w-[110px] cursor-pointer rounded"
      :title="$t('custom.captchaRefresh')"
      @click="refresh"
    />
  </div>
</template>
