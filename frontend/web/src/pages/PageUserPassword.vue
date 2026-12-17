<!-- page-user-password：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <h3 class="panel-title">修改密码</h3>
            <div class="field">
                <label class="field-label">旧密码</label
                ><input class="input" type="password" v-model="form.old_password" />
            </div>
            <div class="field">
                <label class="field-label">新密码</label
                ><input class="input" type="password" v-model="form.password" placeholder="6-20位" />
            </div>
            <div v-if="showTotp" class="field"><label class="field-label">验证器动态码</label><input v-model.trim="form.totp_code" class="input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
            <button class="btn btn-primary" :disabled="submitting" @click="save">
                {{ submitting ? '提交中...' : '修改密码' }}
            </button>
        </div>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-password
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-password',
    data: function () {
        return { form: { old_password: '', password: '', totp_code: '' }, showTotp: false, submitting: false };
    },
    methods: {
        save: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            try {
                await ShopAPI.post('user/password', this.form);
                ShopUtil.toast('密码已修改，请重新登录', 'success');
                setTimeout(function () {
                    location.href = '/#/login';
                }, 1200);
            } catch (e) {
                if ([4601, 4602].includes(Number(e.code))) { this.showTotp = true; this.form.totp_code = ''; }
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
    },
};
</script>
