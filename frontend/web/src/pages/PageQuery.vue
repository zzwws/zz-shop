<template>
    <section class="container page-query">
        <div class="panel query-panel">
            <h1 class="panel-title">订单查询</h1>
            <p class="muted sm query-help">{{ helpText }}</p>
            <form class="query-form" @submit.prevent="search">
                <div class="query-row">
                    <input
                        id="query-identify"
                        class="input query-identify"
                        v-model.trim="identify"
                        aria-label="订单号 / 联系方式"
                        autocomplete="off"
                        placeholder="订单号/联系方式"
                        required
                    />
                    <input
                        v-if="needPassword"
                        id="query-password"
                        class="input query-identify"
                        v-model.trim="password"
                        type="password"
                        aria-label="查询密码"
                        autocomplete="off"
                        placeholder="查询密码"
                        required
                    />
                    <button class="btn btn-primary query-submit" type="submit" :disabled="loading">
                        {{ loading ? '查询中...' : '查询订单' }}
                    </button>
                </div>
            </form>
            <p v-if="store.user" class="muted sm query-member-tip">
                会员订单也可在 <router-link to="/user/orders">我的订单</router-link> 查看。
            </p>
        </div>
        <ui-order-card v-if="order" :order="order" :show-pay="true" :key="order.trade_no" @paid="onPaid"></ui-order-card>
    </section>
</template>

<style scoped>
/* 面板保持整行宽度；输入框固定宽度与按钮并排一行，整体水平居中（与参考站一致） */
.page-query { width: 100%; }
.query-help { margin: 0 0 14px; }
.query-row { display: flex; justify-content: center; align-items: center; gap: 12px; }
.query-identify { width: 300px; flex: none; }
.query-submit { white-space: nowrap; }
.query-member-tip { margin: 12px 0 0; }
.page-query :deep(.order-card-head), .page-query :deep(.order-goods), .page-query :deep(.order-row) { gap: 12px; }
.page-query :deep(.order-no), .page-query :deep(.order-goods span:first-child), .page-query :deep(.order-row span:last-child) { min-width: 0; overflow-wrap: anywhere; }
.page-query :deep(.order-row > :first-child) { flex: none; }
.page-query :deep(.order-row > :last-child) { text-align: right; }
/* 小屏放不下并排时改为竖排，输入框占满面板宽度 */
@media (max-width: 640px) {
    .query-row { flex-direction: column; align-items: stretch; }
    .query-identify { width: auto; }
    .query-submit { align-self: center; }
}
</style>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-query
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-query',
    data: function () {
        return {
            identify: '',
            password: '',
            // 只有服务端定位到“自设查询密码”的订单后才显示并启用密码框
            needPassword: false,
            loading: false,
            order: null,
        };
    },
    computed: {
        /** 密码框出现后提示补充密码，其余情况提示订单号与联系方式任选其一。 */
        helpText: function () {
            return this.needPassword
                ? '已找到订单，请填写购买时设置的查询密码。'
                : '填写订单号或下单时填写的联系方式，任选其一即可查询。';
        },
    },
    watch: {
        /** 换了查询目标就收起结果；密码框先跟随已填密码，查询成功后按订单实际方式校正。 */
        identify: function () {
            this.order = null;
            this.needPassword = Boolean(this.password);
        },
    },
    created: function () {
        // 快捷填充最近的游客订单（下单时已记忆订单号与凭证）
        var last = ShopUtil.lastGuestOrder();
        if (last) {
            this.identify = last.trade_no || '';
            this.password = last.password || '';
            // 旧版本只记忆了密码：直接带密码重试，服务端仍按订单快照校验
            if (this.password) this.needPassword = true;
            this.search();
        }
    },
    methods: {
        /** 订单号或联系方式定位订单，必要时补填密码；只把成功的凭证绑定到结果。 */
        search: async function () {
            if (this.loading) return;
            if (!this.identify) {
                ShopUtil.toast('请输入订单号或联系方式', 'info');
                return;
            }
            if (this.needPassword && !this.password) {
                ShopUtil.toast('请输入查询密码', 'info');
                return;
            }
            this.loading = true;
            this.order = null;
            try {
                const order = await ShopAPI.post('order/query', {
                    identify: this.identify,
                    password: this.password,
                });
                // 只有密码订单才把输入作为凭证带给续付与下载
                const usedPassword = Number(order.query_mode) === 1 ? this.password : '';
                this.order = { ...order, __identify: this.identify, __password: usedPassword };
                // 订单不需要密码时收起密码框，避免把无关输入带到续付与下载
                this.needPassword = usedPassword !== '';
                ShopUtil.rememberGuestOrder(order.trade_no, usedPassword);
            } catch (e) {
                this.order = null;
                // 服务端已定位到自设密码订单：显示密码框，等买家补填后重新提交
                if (e.code === 428 && !this.needPassword) {
                    this.needPassword = true;
                    ShopUtil.toast('该订单需要查询密码', 'info');
                } else if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            } finally {
                this.loading = false;
            }
        },
        /** 续付响应只更新当前显示的订单。 */
        onPaid(order) {
            if (this.order?.trade_no === order.trade_no) this.order = order;
        },
    },
};
</script>
