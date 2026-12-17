<template>
    <div class="user-page">
        <section class="panel">
            <h3 class="panel-title">登录设备</h3>
            <p class="muted sm">会员账号同一时间仅保留一个有效设备。新登录会退出原设备，修改密码或被停用会撤销全部会话。</p>
            <router-link class="btn btn-sm" to="/user/password">修改登录密码</router-link>
            <ui-loading v-if="loading" />
            <p v-else-if="loadError" role="alert">{{ loadError }} <button class="btn btn-sm" @click="load">重试</button></p>
            <ui-empty v-else-if="!items.length" text="暂无有效登录设备" />
            <div v-for="item in items" :key="item.id" class="secret-box">
                <div class="order-row"><strong>{{ item.current ? '当前设备' : '登录设备' }}</strong><span>IP：{{ item.ip || '未知' }}</span></div>
                <p class="muted sm" style="overflow-wrap: anywhere">{{ item.user_agent || '未知浏览器' }}</p>
                <p class="muted sm">登录：{{ item.created_at }} · 最近活动：{{ item.last_seen_at }}</p>
                <button type="button" class="btn btn-sm" :disabled="revoking" @click="revoke(item)">退出{{ item.current ? '当前' : '该' }}设备</button>
            </div>
        </section>
        <section class="panel">
            <h3 class="panel-title">身份验证器</h3>
            <p v-if="statusError" role="alert">{{ statusError }} <button class="btn btn-sm" @click="loadStatus">重试</button></p>
            <template v-else-if="statusLoaded">
                <p class="muted sm">{{ enabled ? '已开启动态码验证' : (available ? '尚未开启动态码验证' : '身份验证器当前不可用') }}</p>
                <p class="muted sm">开启前请将密钥离线保存；丢失密钥后不能通过邮箱关闭验证。支持常用验证器，参数为 SHA1、6位、30秒。</p>
                <template v-if="enabled || available">
                    <div v-if="!secret" class="field"><label class="field-label">当前登录密码</label><input v-model="password" class="input" type="password" autocomplete="current-password" /></div>
                    <template v-if="secret">
                        <p>请在验证器中手动输入密钥：<strong style="overflow-wrap: anywhere">{{ secret }}</strong></p>
                        <p class="muted sm">密钥仅显示在当前页面，请先离线保存。有效期至 {{ expiresText }}。</p>
                    </template>
                    <div v-if="enabled || secret" class="field"><label class="field-label">验证器动态码</label><input v-model.trim="totpCode" class="input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
                    <button v-if="!enabled && !secret" class="btn btn-primary" :disabled="working || !password" @click="begin">设置验证器</button>
                    <button v-if="secret" class="btn btn-primary" :disabled="working || !totpCode" @click="confirmTotp">确认开启</button>
                    <button v-if="secret" class="btn" :disabled="working" @click="clearSecret">取消</button>
                    <button v-if="enabled" class="btn btn-primary" :disabled="working || !password || !totpCode" @click="disableTotp">关闭验证器</button>
                </template>
            </template>
        </section>
        <section class="panel">
            <h3 class="panel-title">提现安全</h3>
            <p class="muted sm">提交提现需验证当前登录密码。输错五次后，请至少等待十分钟再试。</p>
        </section>
    </div>
</template>

<script>
import { api } from '@/core/api.js';

export default {
    name: 'page-user-security',
    data() {
        return { items: [], loading: true, revoking: false, loadError: '', statusLoaded: false, statusError: '', enabled: false, available: false, password: '', totpCode: '', secret: '', expiresAt: 0, expiryTimer: null, working: false, destroyed: false };
    },
    computed: {
        expiresText() { return this.expiresAt ? new Date(this.expiresAt * 1000).toLocaleString() : ''; },
    },
    mounted() {
        this.load();
        this.loadStatus();
    },
    beforeUnmount() {
        this.destroyed = true;
        this.clearSecret();
        this.password = '';
    },
    methods: {
        /** 状态独立加载，设备列表失败不影响验证器操作。 */
        async loadStatus() {
            this.statusError = '';
            try {
                const status = await api.get('security/totpStatus');
                this.enabled = !!Number(status.enabled);
                this.available = !!Number(status.available);
                this.statusLoaded = true;
            } catch (error) { this.statusError = error.message; }
        },
        /** 页面离开、取消或到期时丢弃密钥及动态码。 */
        clearSecret() {
            clearTimeout(this.expiryTimer);
            this.expiryTimer = null;
            this.secret = '';
            this.expiresAt = 0;
            this.totpCode = '';
        },
        /** 密钥只保留在页面内，不使用外部二维码服务或持久化。 */
        async begin() {
            if (this.working) return;
            this.working = true;
            try {
                const result = await api.post('security/totpBegin', { password: this.password });
                this.password = '';
                if (this.destroyed) return;
                this.clearSecret();
                const delay = Number(result.expires_at) * 1000 - Date.now();
                if (delay <= 0) { this.util.toast('密钥已过期，请重新设置', 'error'); return; }
                this.secret = result.secret;
                this.expiresAt = Number(result.expires_at);
                this.expiryTimer = setTimeout(() => { this.clearSecret(); this.util.toast('密钥已过期，请重新设置', 'info'); }, delay);
            } catch (error) { this.util.toast(error.message, 'error'); }
            finally { this.working = false; }
        },
        /** 开关成功后服务端撤销会话，前端同步清理并跳转。 */
        async changeTotp(path, payload) {
            if (this.working) return;
            this.working = true;
            try {
                await api.post(path, payload);
                this.clearSecret();
                this.password = '';
                this.store.user = null;
                this.util.toast('验证器设置已更新，请重新登录', 'success');
                await this.$router.replace('/login');
            } catch (error) { this.totpCode = ''; this.util.toast(error.message, 'error'); }
            finally { this.working = false; }
        },
        /** 使用当前验证器动态码确认绑定。 */
        confirmTotp() {
            if (!this.secret || Date.now() >= this.expiresAt * 1000) { this.clearSecret(); return; }
            return this.changeTotp('security/totpConfirm', { totp_code: this.totpCode });
        },
        /** 关闭时同时校验密码和动态码。 */
        disableTotp() { return this.changeTotp('security/totpDisable', { password: this.password, totp_code: this.totpCode }); },
        /** 从服务端读取有效会话，仅展示所属设备的公开描述。 */
        async load() {
            this.loading = true;
            this.loadError = '';
            try {
                this.items = (await api.get('security/sessions')).items;
            } catch (error) {
                this.loadError = error.message;
            } finally {
                this.loading = false;
            }
        },
        /** 只有服务端确认撤销后才清除前端登录状态。 */
        async revoke(item) {
            if (this.revoking || !window.confirm('确定退出此设备？')) return;
            this.revoking = true;
            try {
                const result = await api.post('security/revoke', { id: item.id });
                if (result.current) {
                    this.store.user = null;
                    await this.$router.push('/login');
                } else {
                    await this.load();
                }
                this.util.toast('设备已退出', 'success');
            } catch (error) {
                this.util.toast(error.message, 'error');
            } finally {
                this.revoking = false;
            }
        },
    },
};
</script>
