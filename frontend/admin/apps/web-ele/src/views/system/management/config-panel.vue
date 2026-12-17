<script lang="ts" setup>
import { $t } from '#/locales';
/**
 * 配置管理面板（GET/POST 同路径 /system.config/edit）
 *
 * - 读取：GET 返回可编辑键值对，按下方分组渲染
 * - 保存：POST 键值对象，后端按 EDITABLE_KEYS 白名单过滤
 */
import { computed, onActivated, onDeactivated, onMounted, onUnmounted, reactive, ref } from 'vue';

import {
  ElButton,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElRadioButton,
  ElRadioGroup,
  ElSwitch,
  ElTabPane,
  ElTabs,
} from 'element-plus';

import { getAuthConfigApi } from '#/api/core/auth';
import { fetchSystemConfig, saveSystemConfig } from '#/api/system';

import { hasNode } from './modules';
import UploadField from './upload-field.vue';

/** 页面可编辑的键（与后端 Config::EDITABLE_KEYS 对应，超出白名单的键后端会忽略） */
const EDITABLE_KEYS = [
  'url',
  'title',
  'keywords',
  'description',
  'footer',
  'email',
  'phone',
  'qq',
  'weixin',
  'logo_title',
  'logo_image',
  'favicon',
  'e_status',
  'e_smtp_secure',
  'e_host',
  'e_port',
  'e_username',
  'e_password',
  'e_from_name',
  'e_set_from',
  'e_char_set',
  'upload_type',
  'upload_allow_ext',
  'upload_allow_size',
  'qnoss_bucket',
  'qnoss_access_key',
  'qnoss_secret_key',
  'qnoss_domain',
  'qnoss_save_path',
  'tecos_bucket',
  'txcos_secret_id',
  'txcos_secret_key',
  'txcos_region',
  'txcos_domain',
  'txcos_save_path',
  'alioss_bucket',
  'alioss_access_key_id',
  'alioss_access_key_secret',
  'alioss_endpoint',
  'alioss_domain',
  'alioss_save_path',
  'cdn_type',
  'cdn_qnoss_access_key',
  'cdn_qnoss_secret_key',
  'cdn_txcos_access_key',
  'cdn_txcos_secret_key',
  'cdn_alioss_access_key',
  'cdn_alioss_secret_key',
  'sms_status',
  'ali_sign',
  'ali_AccessKeyId',
  'ali_Secret',
  'ip_region_api',
  'ip_region_field',
];

/** 表单数据（仅含可编辑键，值为字符串） */
const form = reactive<Record<string, string>>({});
const loading = ref(false);
const saving = ref(false);

/** 是否有保存权限（配置写节点 system.config/edit） */
const canEdit = computed(() => hasNode('system.config/edit'));

/** 读取配置并填充表单 */
async function load() {
  loading.value = true;
  try {
    const data = await fetchSystemConfig();
    for (const key of EDITABLE_KEYS) {
      form[key] = String(data?.[key] ?? '');
    }
  } catch {
    // 错误提示由全局拦截器弹出
  } finally {
    loading.value = false;
  }
}

/** 保存配置（提交全部可编辑键值，与旧后台整页提交行为一致） */
async function save() {
  saving.value = true;
  try {
    const data: Record<string, string> = {};
    for (const key of EDITABLE_KEYS) {
      data[key] = form[key] ?? '';
    }
    await saveSystemConfig(data);
    // 保存已成功，品牌刷新失败不应误报保存失败；下次进入页面仍会重新读取。
    await getAuthConfigApi().catch(() => {});
    ElMessage.success($t('system.savedSuccessfully'));
    await load();
  } catch {
    // 错误提示由全局拦截器弹出
  } finally {
    saving.value = false;
  }
}

onMounted(load);
// 缓存页面停用时也清除凭据，避免长期留在组件内存。
function clearForm() {
  for (const key of Object.keys(form)) delete form[key];
}
onDeactivated(clearForm);
onActivated(() => {
  if (Object.keys(form).length === 0 && !loading.value) void load();
});
onUnmounted(clearForm);
</script>

<template>
  <div class="p-4">
    <ElTabs v-loading="loading" type="border-card">
      <!-- 网站设置 -->
      <ElTabPane :label="$t('system.siteSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.siteURL')" required>
            <ElInput v-model="form.url" :placeholder="$t('system.enterTheSiteURL')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.siteTitle')" required>
            <ElInput v-model="form.title" :placeholder="$t('system.enterTheSiteTitle')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.siteKeywords')">
            <ElInput v-model="form.keywords" :placeholder="$t('system.enterSiteKeywords')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.siteDescription')">
            <ElInput v-model="form.description" :placeholder="$t('system.enterASiteDescription')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.siteFooter')">
            <ElInput v-model="form.footer" :placeholder="$t('system.enterTheSiteFooter')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.ipLookupAPI')">
            <ElInput
              v-model="form.ip_region_api"
              :placeholder="$t('system.ipLookupURLIpIsTheIPPlaceholder')"
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.responseFields')">
            <ElInput
              v-model="form.ip_region_field"
              :placeholder="$t('system.commaSeparatedJSONFieldsFieldsBeforeFormThe')"
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.phoneNumber')">
            <ElInput v-model="form.phone" :placeholder="$t('system.enterAPhoneNumber')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.qqNumber')">
            <ElInput v-model="form.qq" :placeholder="$t('system.enterAQQNumber')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.wechatID')">
            <ElInput v-model="form.weixin" :placeholder="$t('system.enterAWeChatID')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.email')">
            <ElInput v-model="form.email" :placeholder="$t('system.enterAnEmailAddress')" />
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <!-- LOGO设置 -->
      <ElTabPane :label="$t('system.logoSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.logoTitle')" required>
            <ElInput v-model="form.logo_title" :placeholder="$t('system.enterALogoTitle')" />
            <div class="w-full text-xs text-muted-foreground">
              {{ $t('system.logoTip') }}
            </div>
          </ElFormItem>
          <ElFormItem :label="$t('system.logoImage')" required>
            <UploadField
              v-model="form.logo_image"
              type="logo_image"
              :tip="$t('system.recommendedSize64x64PNGJPGICOAndJPEG')"
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.favicon')" required>
            <UploadField
              v-model="form.favicon"
              type="favicon"
              :tip="$t('system.recommendedSize16x16Or32x32PreferablyICOUploading')"
            />
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <!-- 邮箱设置 -->
      <ElTabPane :label="$t('system.mailSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.mailService')">
            <ElSwitch
              v-model="form.e_status"
              active-value="1"
              inactive-value="0"
              :active-text="$t('system.on')"
              :inactive-text="$t('system.disabled')"
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.mailEncoding')" required>
            <ElInput v-model="form.e_char_set" :placeholder="$t('system.eGUtf8')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smtpPort')" required>
            <ElInput v-model="form.e_port" :placeholder="$t('system.enterTheSMTPPort')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smtpHost')" required>
            <ElInput v-model="form.e_host" :placeholder="$t('system.enterTheSMTPHost')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smtpUsername')" required>
            <ElInput v-model="form.e_username" :placeholder="$t('system.enterTheSMTPUsername')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smtpPassword')" required>
            <ElInput
              v-model="form.e_password"
              :placeholder="$t('system.enterTheSMTPPassword')"
              show-password
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.smtpSecurity')" required>
            <ElInput v-model="form.e_smtp_secure" :placeholder="$t('system.sslTlsLeaveBlankForNone')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.senderName')" required>
            <ElInput v-model="form.e_from_name" :placeholder="$t('system.enterTheSenderName')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.senderEmail')" required>
            <ElInput v-model="form.e_set_from" :placeholder="$t('system.enterTheSenderEmail')" />
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <!-- 上传设置 -->
      <ElTabPane :label="$t('system.uploadSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.storageMethod')">
            <ElRadioGroup v-model="form.upload_type">
              <ElRadioButton
                v-for="item in [
                  { label: $t('system.localStorage'), value: '0' },
                  { label: $t('system.qiniuOSS'), value: '1' },
                  { label: $t('system.tencentCOS'), value: '2' },
                  { label: $t('system.alibabaOSS'), value: '3' },
                ]"
                :key="item.value"
                :value="item.value"
              >
                {{ item.label }}
              </ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem :label="$t('system.allowedTypes')" required>
            <ElInput v-model="form.upload_allow_ext" :placeholder="$t('system.separateWithCommasEGJpgPngGif')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.maximumSizeMB')" required>
            <ElInput v-model="form.upload_allow_size" :placeholder="$t('system.eG10')" />
          </ElFormItem>

          <template v-if="form.upload_type === '1'">
            <ElFormItem :label="$t('system.qiniuAccessKey')">
              <ElInput v-model="form.qnoss_access_key" />
            </ElFormItem>
            <ElFormItem :label="$t('system.qiniuSecretKey')">
              <ElInput v-model="form.qnoss_secret_key" show-password />
            </ElFormItem>
            <ElFormItem :label="$t('system.bucket')">
              <ElInput v-model="form.qnoss_bucket" />
            </ElFormItem>
            <ElFormItem :label="$t('system.accessDomain')">
              <ElInput v-model="form.qnoss_domain" :placeholder="$t('system.eGHttpsXxxBktClouddnCom')" />
            </ElFormItem>
            <ElFormItem :label="$t('system.savePath')">
              <ElInput v-model="form.qnoss_save_path" :placeholder="$t('system.eGZzfile')" />
            </ElFormItem>
          </template>

          <template v-if="form.upload_type === '2'">
            <ElFormItem :label="$t('system.tencentAccessKey')">
              <ElInput v-model="form.txcos_secret_id" />
            </ElFormItem>
            <ElFormItem :label="$t('system.tencentSecretKey')">
              <ElInput v-model="form.txcos_secret_key" show-password />
            </ElFormItem>
            <ElFormItem :label="$t('system.bucketRegion')">
              <ElInput v-model="form.txcos_region" :placeholder="$t('system.eGApGuangzhou')" />
            </ElFormItem>
            <ElFormItem :label="$t('system.bucketName')">
              <ElInput v-model="form.tecos_bucket" />
            </ElFormItem>
            <ElFormItem :label="$t('system.accessDomain')">
              <ElInput v-model="form.txcos_domain" />
            </ElFormItem>
            <ElFormItem :label="$t('system.savePath')">
              <ElInput v-model="form.txcos_save_path" :placeholder="$t('system.eGZzfile')" />
            </ElFormItem>
          </template>

          <template v-if="form.upload_type === '3'">
            <ElFormItem :label="$t('system.alibabaAccessKey')">
              <ElInput v-model="form.alioss_access_key_id" />
            </ElFormItem>
            <ElFormItem :label="$t('system.alibabaSecretKey')">
              <ElInput v-model="form.alioss_access_key_secret" show-password />
            </ElFormItem>
            <ElFormItem :label="$t('system.endpoint')">
              <ElInput v-model="form.alioss_endpoint" :placeholder="$t('system.eGHttpsOssCnShenzhenAliyuncsCom')" />
            </ElFormItem>
            <ElFormItem :label="$t('system.bucketName2')">
              <ElInput v-model="form.alioss_bucket" />
            </ElFormItem>
            <ElFormItem :label="$t('system.accessDomain')">
              <ElInput v-model="form.alioss_domain" />
            </ElFormItem>
            <ElFormItem :label="$t('system.savePath')">
              <ElInput v-model="form.alioss_save_path" :placeholder="$t('system.eGZzfile')" />
            </ElFormItem>
          </template>
        </ElForm>
      </ElTabPane>

      <!-- CDN设置 -->
      <ElTabPane :label="$t('system.cdnSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.cdnProvider')">
            <ElRadioGroup v-model="form.cdn_type">
              <ElRadioButton
                v-for="item in [
                  { label: $t('system.off'), value: '0' },
                  { label: $t('system.qiniuCloud'), value: '1' },
                  { label: $t('system.tencentCloud'), value: '2' },
                  { label: $t('system.alibabaCloud'), value: '3' },
                ]"
                :key="item.value"
                :value="item.value"
              >
                {{ item.label }}
              </ElRadioButton>
            </ElRadioGroup>
            <div class="w-full text-xs text-muted-foreground">
              {{ $t('system.cdnTip') }}
            </div>
          </ElFormItem>

          <template v-if="form.cdn_type === '1'">
            <ElFormItem :label="$t('system.qiniuAccessKey')">
              <ElInput v-model="form.cdn_qnoss_access_key" />
            </ElFormItem>
            <ElFormItem :label="$t('system.qiniuSecretKey')">
              <ElInput v-model="form.cdn_qnoss_secret_key" show-password />
            </ElFormItem>
          </template>
          <template v-if="form.cdn_type === '2'">
            <ElFormItem :label="$t('system.tencentAccessKey')">
              <ElInput v-model="form.cdn_txcos_access_key" />
            </ElFormItem>
            <ElFormItem :label="$t('system.tencentSecretKey')">
              <ElInput v-model="form.cdn_txcos_secret_key" show-password />
            </ElFormItem>
          </template>
          <template v-if="form.cdn_type === '3'">
            <ElFormItem :label="$t('system.alibabaAccessKey')">
              <ElInput v-model="form.cdn_alioss_access_key" />
            </ElFormItem>
            <ElFormItem :label="$t('system.alibabaSecretKey')">
              <ElInput v-model="form.cdn_alioss_secret_key" show-password />
            </ElFormItem>
          </template>
        </ElForm>
      </ElTabPane>

      <!-- 短信设置 -->
      <ElTabPane :label="$t('system.smsSettings')">
        <ElForm class="max-w-xl pt-4" label-width="120px">
          <ElFormItem :label="$t('system.smsService')">
            <ElSwitch
              v-model="form.sms_status"
              active-value="1"
              inactive-value="0"
              :active-text="$t('system.on')"
              :inactive-text="$t('system.disabled')"
            />
          </ElFormItem>
          <ElFormItem :label="$t('system.smsSignature')" required>
            <ElInput v-model="form.ali_sign" :placeholder="$t('system.enterTheAlibabaCloudSMSSignature')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smsAccessKey')">
            <ElInput v-model="form.ali_AccessKeyId" :placeholder="$t('system.leaveBlankToKeepTheCurrentAccessKey')" />
          </ElFormItem>
          <ElFormItem :label="$t('system.smsSecretKey')">
            <ElInput v-model="form.ali_Secret" :placeholder="$t('system.leaveBlankToKeepTheCurrentSecretKey')" show-password />
          </ElFormItem>
        </ElForm>
      </ElTabPane>
    </ElTabs>

    <div v-if="canEdit" class="mt-4 flex justify-center">
      <ElButton
        :disabled="loading"
        :loading="saving"
        class="w-40"
        size="large"
        type="primary"
        @click="save"
      >
        {{ $t('system.save') }}
      </ElButton>
    </div>
    <div v-else class="mt-4 text-center text-sm text-muted-foreground">
      {{ $t('system.readonly') }}
    </div>
  </div>
</template>
