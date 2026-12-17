<!-- page-user-withdraw：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <h3 class="panel-title">余额提现</h3>
            <div v-if="!store.site.withdraw_enable" class="auth-closed">当前站点未开放提现</div>
            <template v-else
                ><div class="field">
                    <label class="field-label">提现金额（元）</label
                    ><input class="input" v-model.trim="amount" type="number" min="1" />
                </div>
                <div class="field">
                    <label class="field-label">收款方式</label>
                    <div class="chips">
                        <a
                            v-for="t in allowedTypes"
                            :key="t"
                            class="chip"
                            :class="{ active: type === t }"
                            @click.prevent="type = t"
                            >{{ typeName && t === type ? typeName : { 0: '支付宝', 1: '微信', 2: 'USDT' }[t] }}</a
                        >
                    </div>
                </div>
                <div class="field">
                    <label class="field-label">收款账号</label
                    ><input class="input" v-model.trim="account" :placeholder="typeName ? typeName + '账号' : ''" />
                </div>
                <div class="field">
                    <label class="field-label" for="withdraw-password">当前登录密码</label>
                    <input id="withdraw-password" class="input" v-model="password" type="password" autocomplete="current-password" />
                </div>
                <div v-if="showTotp" class="field"><label class="field-label">验证器动态码</label><input v-model.trim="totpCode" class="input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" /></div>
                <button class="btn btn-primary btn-block" :disabled="submitting || !amount || !account || !password" @click="submit">
                    {{ submitting ? '提交中...' : '提交申请' }}
                </button></template
            >
        </div>
        <div class="panel">
            <h3 class="panel-title">提现记录</h3>
            <ui-loading v-if="loading"></ui-loading><ui-empty v-else-if="!list.length" text="暂无提现记录"></ui-empty>
            <table v-else class="table">
                <thead>
                    <tr>
                        <th>单号</th>
                        <th>金额</th>
                        <th>到账</th>
                        <th>方式</th>
                        <th>状态</th>
                        <th>申请时间</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="w in list" :key="w.trade_no">
                        <td>{{ w.trade_no }}</td>
                        <td>¥{{ util.money(w.amount) }}</td>
                        <td>¥{{ util.money(w.real_amount) }}</td>
                        <td>{{ w.type_name }}</td>
                        <td>
                            <span class="badge" :class="'badge-' + stCls(w.status)">{{ stText(w.status) }}</span>
                            <div v-if="w.message" class="muted sm">{{ w.message }}</div>
                        </td>
                        <td>{{ util.time(w.create_time) }}</td>
                    </tr>
                </tbody>
            </table>
            <ui-pagination :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
        </div>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-withdraw
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-withdraw',
    data: function () {
        return {
            amount: '',
            type: 0,
            account: '',
            password: '',
            totpCode: '',
            showTotp: false,
            submitting: false,
            list: [],
            count: 0,
            page: 1,
            limit: 10,
            loading: true,
        };
    },
    computed: {
        allowedTypes: function () {
            var allow = String(this.store.site.withdraw_types || '').split(',');
            return allow
                .filter(function (t) {
                    return t !== '';
                })
                .map(Number);
        },
        typeName: function () {
            var map = { 0: '支付宝', 1: '微信', 2: 'USDT' };
            return map[this.type];
        },
    },
    created: function () {
        if (this.allowedTypes.length) {
            this.type = this.allowedTypes[0];
        }
        this.load(1);
    },
    methods: {
        load: async function (page) {
            this.page = page || 1;
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/withdraws', { page: this.page, limit: this.limit });
                this.list = res.list;
                this.count = res.count;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        /** 提交时立即清除输入框中的密码，失败时需重新输入。 */
        submit: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            const payload = {
                amount: Number(this.amount),
                type: this.type,
                account: this.account,
                password: this.password,
                totp_code: this.totpCode,
            };
            this.password = '';
            this.totpCode = '';
            try {
                const request = ShopAPI.post('user/withdraw', payload);
                payload.password = '';
                await request;
                ShopUtil.toast('提现申请已提交，请等待审核', 'success');
                this.amount = '';
                this.load(1);
            } catch (e) {
                if ([4601, 4602].includes(Number(e.code))) this.showTotp = true;
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
        stText: function (s) {
            return ['处理中', '已打款', '已驳回'][s] || '未知';
        },
        stCls: function (s) {
            return ['warn', 'success', 'danger'][s] || 'muted';
        },
    },
};
</script>
