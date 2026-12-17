<script lang="ts" setup>
import { onMounted, reactive, ref } from 'vue';
import { Page } from '@vben/common-ui';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElForm, ElFormItem, ElInput, ElLoading, ElMessage, ElOption, ElSelect, ElSwitch } from 'element-plus';

// 局部注册加载指令，避免依赖应用是否全局安装 Element Plus。
const vLoading = ElLoading.directive;
import { fetchShopDetail, submitShopAction } from '#/api/shop-operations';
import RichTextEditor from '#/views/shop/components/rich-text-editor.vue';
import { hasNode } from '#/views/system/management/modules';

const form = reactive<Record<string, any>>({}); const themes = ref<any[]>([]); const settings = ref<any[]>([]); const selectedTypes = ref<string[]>([]); const loading = ref(false); const themeError = ref(false);
// 仅隐藏后台选项，不改动已有的提现渠道配置。
const withdrawOptions = [{ value: '0', label: '支付宝' }, { value: '1', label: '微信' }];
const visibleWithdrawTypes = new Set(withdrawOptions.map(({ value }) => value));

/** 读取存量渠道，保存时保留页面上不可编辑的选项。 */
function savedWithdrawTypes(): string[] {
  return String(form.shop_withdraw_types ?? '').split(',').map((type) => type.trim()).filter(Boolean);
}
const sections = [
 { title:'基础信息', fields:[['shop_name','店铺名称'],['shop_notice','店铺公告'],['shop_keywords','店铺关键词'],['shop_service_qq','客服QQ'],['shop_service_url','在线客服']] },
 { title:'注册与交易', fields:[['shop_registered','开放注册'],['shop_guest_buy','游客购买'],['shop_order_captcha','下单图形验证码'],['shop_purchase_form_enable','商品购买字段'],['shop_order_close_minutes','订单自动关闭（分钟，0为不关闭）']] },
 { title:'充值设置', fields:[['shop_recharge_min','充值最低金额'],['shop_recharge_max','充值最高金额'],['shop_recharge_welfare','充值赠送（每行充值金额-赠送金额）']] },
 { title:'推广与提现', fields:[['shop_promote_enable','推广返佣'],['shop_withdraw_enable','余额提现'],['shop_withdraw_min','提现最低金额'],['shop_withdraw_fee','提现手续费%']] },
];
const switches = ['shop_registered','shop_guest_buy','shop_order_captcha','shop_purchase_form_enable','shop_promote_enable','shop_withdraw_enable'];
/** 获取已保存的店铺配置及当前主题设置。 */
async function load() { loading.value = true; try { const result = await fetchShopDetail('config','edit'); Object.assign(form, result.data); themes.value = result.themes; settings.value = result.themeSettings; selectedTypes.value = savedWithdrawTypes().filter((type) => visibleWithdrawTypes.has(type)); themeError.value = false; } finally { loading.value = false; } }
/** 切换主题时读取公开的主题声明，避免把旧主题设置写入新主题。 */
async function changeTheme(name: string) { themeError.value = true; try { const response = await fetch(`/static/web/themes/${encodeURIComponent(name)}/config.json`); if (!response.ok) throw new Error('主题配置读取失败'); const data = await response.json(); settings.value = (data.settings || []).map((item: any) => ({ ...item, value: item.default ?? '' })); themeError.value = false; } catch { ElMessage.error('主题配置读取失败，请重试或重新加载页面'); } }
/** 公告编辑器实例：用编辑器的文档结构判断“只有空段落”的内容。 */
const noticeEditor = ref<InstanceType<typeof RichTextEditor> | null>(null);
/** 公告编辑器渲染在 v-for 的字段循环里，字符串 ref 会被收集成数组，这里用函数 ref 归一成单个实例。 */
function setNoticeEditor(instance: InstanceType<typeof RichTextEditor> | null) {
  noticeEditor.value = instance ?? null;
}

/** 一次提交全部配置，确保主题设置不会被后端清空。 */
async function save() {
  if (themeError.value) return;
  const hiddenTypes = savedWithdrawTypes().filter((type) => !visibleWithdrawTypes.has(type));
  const payload: Record<string, any> = { ...form, shop_withdraw_types: [...selectedTypes.value, ...hiddenTypes].join(',') };
  // 公告只有空段落/空列表时按清空公告提交，不把 <p></p> 当作有效公告
  if (noticeEditor.value?.isEmpty) payload.shop_notice = '';
  for (const item of settings.value) payload[`theme_set_${item.key}`] = item.value;
  await submitShopAction('config','edit',payload);
  ElMessage.success('保存成功');
  await load();
}
onMounted(load);
</script>
<template>
 <Page auto-content-height><div v-loading="loading" class="bg-bg p-4"><el-form label-width="210px" style="max-width:900px" class="rich-text-form">
  <template v-for="section in sections" :key="section.title"><h3 class="mb-4 mt-5 font-bold">{{ section.title }}</h3><el-form-item v-for="field in section.fields" :key="field[0]" :label="field[1]"><el-switch v-if="switches.includes(field[0]!)" v-model="form[field[0]!]" active-value="1" inactive-value="0" /><RichTextEditor v-else-if="field[0] === 'shop_notice'" :ref="setNoticeEditor" v-model="form[field[0]!]" :min-height="180" /><el-input v-else v-model="form[field[0]!]" :type="field[0] === 'shop_recharge_welfare' ? 'textarea' : 'text'" /><span v-if="field[0] === 'shop_purchase_form_enable'" class="w-full text-xs leading-5 text-muted-foreground">开启后可在商品编辑中配置购买前需填写的字段（最多10项）；关闭后不能再改字段，但已有配置的商品仍按原规则要求买家填写。</span></el-form-item></template>
  <el-form-item label="提现方式"><el-checkbox-group v-model="selectedTypes"><el-checkbox v-for="option in withdrawOptions" :key="option.value" :value="option.value">{{ option.label }}</el-checkbox></el-checkbox-group></el-form-item>
  <h3 class="mb-4 mt-5 font-bold">前台模板</h3><el-form-item label="选择模板"><el-select v-model="form.web_theme" @change="changeTheme"><el-option v-for="theme in themes" :key="theme.name" :value="theme.name" :label="`${theme.title}（${theme.name}）${theme.complete ? '' : ' [不完整]'}`" /></el-select></el-form-item><el-form-item v-for="item in settings" :key="item.key" :label="item.label"><el-input v-model="item.value" /></el-form-item>
  <el-form-item><el-button v-if="hasNode('shop.config/edit')" type="primary" :disabled="themeError" @click="save">保存配置</el-button></el-form-item>
 </el-form></div></Page>
</template>

<style scoped>
/* 富文本编辑器按表单宽度自适应，避免固定 900px 表单在窄屏下横向溢出 */
.rich-text-form :deep(.vben-tiptap) {
  width: 100%;
  max-width: 100%;
}
.rich-text-form :deep(.vben-tiptap__content) {
  word-break: break-word;
}
</style>
