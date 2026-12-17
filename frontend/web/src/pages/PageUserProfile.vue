<!-- page-user-profile：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <h3 class="panel-title">个人资料</h3>
            <div class="field">
                <label class="field-label" for="avatar-upload">会员头像（JPG、PNG、GIF、WebP，不超过2MB）</label>
                <img v-if="store.user.avatar" :src="store.user.avatar" alt="当前头像" class="avatar big" style="object-fit: cover" />
                <input id="avatar-upload" type="file" accept="image/jpeg,image/png,image/gif,image/webp" :disabled="uploading" @change="uploadAvatar" />
                <span v-if="uploading" class="muted sm">上传中...</span>
            </div>
            <div class="field">
                <label class="field-label">邮箱</label
                ><input class="input" v-model.trim="form.email" placeholder="用于接收发货通知与找回密码" />
            </div>
            <div class="field">
                <label class="field-label">手机号</label><input class="input" v-model.trim="form.phone" />
            </div>
            <h3 class="panel-title">提现收款账号</h3>
            <div class="field">
                <label class="field-label">支付宝账号</label><input class="input" v-model.trim="form.alipay" />
            </div>
            <div class="field">
                <label class="field-label">微信账号</label><input class="input" v-model.trim="form.wechat" />
            </div>
            <div class="field">
                <label class="field-label">USDT钱包地址</label><input class="input" v-model.trim="form.usdt" />
            </div>
            <div v-if="showCredentials || (totpEnabled && contactChanged)" class="field"><label class="field-label">当前登录密码</label><input v-model="password" class="input" type="password" autocomplete="current-password" /></div>
            <div v-if="showCredentials || (totpEnabled && contactChanged)" class="field"><label class="field-label">验证器动态码</label><input v-model.trim="totpCode" class="input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
            <button class="btn btn-primary" :disabled="submitting" @click="save">
                {{ submitting ? '保存中...' : '保存' }}
            </button>
        </div>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-profile
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-profile',
    data: function () {
        return { form: { email: '', phone: '', alipay: '', wechat: '', usdt: '' }, originalEmail: '', originalPhone: '', totpEnabled: false, showCredentials: false, password: '', totpCode: '', submitting: false, uploading: false };
    },
    computed: {
        /** 只有联系方式发生变化时，已绑定用户才需额外身份验证。 */
        contactChanged() { return this.form.email !== this.originalEmail || this.form.phone !== this.originalPhone; },
    },
    created: async function () {
        try {
            const status = await ShopAPI.get('security/totpStatus');
            this.totpEnabled = !!Number(status.enabled);
        } catch (e) { if (e.apiError) ShopUtil.toast(e.message, 'error'); }
        try {
            var res = await ShopAPI.get('user/profile');
            this.form = { email: res.email || '', phone: res.phone || '', alipay: res.alipay, wechat: res.wechat, usdt: res.usdt };
            this.originalEmail = this.form.email;
            this.originalPhone = this.form.phone;
        } catch (e) {
            if (e.apiError) {
                ShopUtil.toast(e.message, 'error');
            }
        }
    },
    methods: {
        /** 头像即时上传保存，服务端再次校验实际文件内容。 */
        uploadAvatar: async function (event) {
            var input = event.target;
            var file = input.files[0];
            if (!file || this.uploading) return;
            if (!['image/jpeg', 'image/png', 'image/gif', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024 || !file.size) {
                ShopUtil.toast('请选择不超过2MB的 JPG、PNG、GIF 或 WebP 图片', 'error');
                input.value = '';
                return;
            }
            this.uploading = true;
            try {
                var data = new FormData();
                data.append('file', file);
                var result = await ShopAPI.post('user/avatarUpload', data);
                if (this.store.user) this.store.user.avatar = result.avatar;
                ShopUtil.toast('头像上传成功', 'success');
            } catch (e) {
                if (e.apiError) ShopUtil.toast(e.message, 'error');
            } finally {
                this.uploading = false;
                input.value = '';
            }
        },
        save: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            try {
                await ShopAPI.post('user/profileSave', { ...this.form, password: this.password, totp_code: this.totpCode });
                this.originalEmail = this.form.email;
                this.originalPhone = this.form.phone;
                this.password = '';
                this.totpCode = '';
                this.showCredentials = false;
                ShopUtil.toast('保存成功', 'success');
            } catch (e) {
                if ([4601, 4602].includes(Number(e.code))) { this.showCredentials = true; this.totpCode = ''; }
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
    },
};
</script>
