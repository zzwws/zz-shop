<!-- page-auth：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <section class="container page-auth">
        <div class="auth-card panel">
            <div class="auth-tabs">
                <a :class="{ active: tab === 'login' }" @click.prevent="tab = 'login'">登录</a
                ><a :class="{ active: tab === 'register' }" @click.prevent="tab = 'register'">注册</a>
            </div>
            <form v-if="tab === 'login'" class="auth-form" @submit.prevent="doLogin">
                <div class="field">
                    <label class="field-label">账号</label
                    ><input class="input" v-model.trim="login.account" placeholder="用户名 / 邮箱 / 手机号" />
                </div>
                <div class="field">
                    <label class="field-label">密码</label
                    ><input class="input" type="password" v-model="login.password" placeholder="登录密码" />
                </div>
                <div v-if="loginTotp" class="field"><label class="field-label">验证器动态码</label><input class="input" v-model.trim="login.totp_code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
                <button class="btn btn-primary btn-block" :disabled="submitting" type="submit">
                    {{ submitting ? '登录中...' : '立即登录' }}
                </button>
                <div class="auth-links">
                    <a v-if="store.site.registered" @click.prevent="tab = 'register'">没有账号？立即注册</a
                    ><a @click.prevent="tab = 'forgot'">忘记密码</a>
                </div>
            </form>
            <form v-else-if="tab === 'register'" class="auth-form" @submit.prevent="doRegister">
                <div v-if="!store.site.registered" class="auth-closed">当前站点未开放注册</div>
                <div class="field">
                    <label class="field-label">用户名</label
                    ><input class="input" v-model.trim="reg.username" placeholder="3-16位字母、数字或下划线" />
                </div>
                <div class="field">
                    <label class="field-label">密码</label
                    ><input class="input" type="password" v-model="reg.password" placeholder="6-20位密码" />
                </div>
                <div class="field">
                    <label class="field-label">确认密码</label
                    ><input class="input" type="password" v-model="reg.password2" placeholder="再次输入密码" />
                </div>
                <div class="field">
                    <label class="field-label">邮箱 <span class="muted">选填</span></label
                    ><input class="input" v-model.trim="reg.email" placeholder="用于接收发货通知与找回密码" />
                </div>
                <div class="field">
                    <label class="field-label">邀请码 <span class="muted">选填</span></label
                    ><input class="input" v-model.trim="reg.invite_code" placeholder="推广邀请码（选填）" />
                </div>
                <button
                    class="btn btn-primary btn-block"
                    :disabled="submitting || !store.site.registered"
                    type="submit"
                >
                    {{ submitting ? '注册中...' : '立即注册' }}
                </button>
                <div class="auth-links"><a @click.prevent="tab = 'login'">已有账号？去登录</a></div>
            </form>
            <form v-else class="auth-form" @submit.prevent="doReset">
                <div class="field">
                    <label class="field-label">邮箱</label
                    ><input class="input" v-model.trim="forgot.email" placeholder="账号绑定的邮箱" />
                </div>
                <div class="field">
                    <label class="field-label">验证码</label>
                    <div class="input-group">
                        <input class="input" v-model.trim="forgot.code" placeholder="6位验证码" /><button
                            type="button"
                            class="btn"
                            :disabled="codeSending"
                            @click="doSendCode"
                        >
                            {{ codeSending ? '发送中...' : '获取验证码' }}
                        </button>
                    </div>
                </div>
                <div class="field">
                    <label class="field-label">新密码</label
                    ><input class="input" type="password" v-model="forgot.password" placeholder="6-20位新密码" />
                </div>
                <div v-if="resetTotp" class="field"><label class="field-label">验证器动态码</label><input class="input" v-model.trim="forgot.totp_code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
                <button class="btn btn-primary btn-block" :disabled="submitting" type="submit">
                    {{ submitting ? '提交中...' : '重置密码' }}
                </button>
                <div class="auth-links"><a @click.prevent="tab = 'login'">返回登录</a></div>
            </form>
        </div>
    </section>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-auth
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-auth',
    data: function () {
        return {
            tab: 'login',
            submitting: false,
            codeSending: false,
            loginTotp: false,
            resetTotp: false,
            login: { account: '', password: '', totp_code: '' },
            reg: { username: '', password: '', password2: '', email: '', invite_code: ShopUtil.inviteCode() },
            forgot: { email: '', code: '', password: '', totp_code: '' },
        };
    },
    watch: {
        tab: function (v) {
            if (this.$route.query.tab !== v) {
                this.$router.replace({ path: '/login', query: Object.assign({}, this.$route.query, { tab: v }) });
            }
        },
    },
    created: function () {
        ShopUtil.rememberInvite();
        var tab = String(this.$route.query.tab || 'login');
        this.tab = ['login', 'register', 'forgot'].indexOf(tab) > -1 ? tab : 'login';
        // 推广链接直达：带invite参数默认进注册页
        if (this.$route.query.invite) {
            this.reg.invite_code = String(this.$route.query.invite);
            this.tab = 'register';
        }
    },
    methods: {
        afterAuth: function (user) {
            this.store.user = user;
            ShopUtil.toast('欢迎回来，' + user.username, 'success');
            var redirect = String(this.$route.query.redirect || '/user');
            this.$router.replace(redirect);
        },
        doLogin: async function () {
            if (this.submitting) {
                return;
            }
            if (!this.login.account || !this.login.password) {
                ShopUtil.toast('请输入账号和密码', 'info');
                return;
            }
            this.submitting = true;
            try {
                var res = await ShopAPI.post('auth/login', this.login);
                this.afterAuth(res.user);
            } catch (e) {
                if ([4601, 4602].includes(Number(e.code))) { this.loginTotp = true; this.login.totp_code = ''; }
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
        doRegister: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            try {
                var res = await ShopAPI.post('auth/register', this.reg);
                this.afterAuth(res.user);
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
        doSendCode: async function () {
            if (this.codeSending) {
                return;
            }
            this.codeSending = true;
            try {
                var res = await ShopAPI.post('auth/sendCode', { email: this.forgot.email });
                ShopUtil.toast(res === undefined ? '验证码已发送' : '验证码已发送，请查收邮件', 'success');
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.codeSending = false;
        },
        doReset: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            try {
                await ShopAPI.post('auth/reset', this.forgot);
                ShopUtil.toast('密码已重置，请登录', 'success');
                this.tab = 'login';
                this.login.account = this.forgot.email;
            } catch (e) {
                if ([4601, 4602].includes(Number(e.code))) { this.resetTotp = true; this.forgot.totp_code = ''; }
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
    },
};
</script>
