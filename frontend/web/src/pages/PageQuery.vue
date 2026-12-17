<template>
    <section class="container page-query">
        <div class="panel query-panel">
            <h1 class="panel-title">订单查询</h1>
            <p class="muted sm query-help">游客请使用订单号和购买时设置或生成的查询密码。</p>
            <form class="query-form" @submit.prevent="search">
                <div class="field">
                    <label class="field-label" for="query-trade-no">订单号</label>
                    <input
                        id="query-trade-no"
                        class="input"
                        v-model.trim="tradeNo"
                        inputmode="numeric"
                        autocomplete="off"
                        placeholder="请输入18位订单号"
                        required
                    />
                </div>
                <div class="field">
                    <label class="field-label" for="query-password">查询密码</label>
                    <input
                        id="query-password"
                        class="input"
                        v-model.trim="password"
                        type="password"
                        autocomplete="off"
                        placeholder="购买时设置或生成的查询密码"
                        required
                    />
                </div>
                <button class="btn btn-primary" type="submit" :disabled="loading">
                    {{ loading ? '查询中...' : '查询订单' }}
                </button>
            </form>
            <p v-if="store.user" class="muted sm query-member-tip">
                会员订单也可在 <router-link to="/user/orders">我的订单</router-link> 查看。
            </p>
        </div>
        <ui-order-card v-if="order" :order="order" :show-pay="true" :key="order.trade_no"></ui-order-card>
    </section>
</template>

<style scoped>
/* 查询面板与结果使用同一个商城容器；小屏把两个凭据和按钮按录入顺序排列。 */
.page-query { width: 100%; }
.query-help { margin: 0 0 16px; }
.query-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)) auto; align-items: end; gap: 12px; }
.query-form .field { min-width: 0; margin: 0; }
.query-form .btn { white-space: nowrap; }
.query-member-tip { margin: 12px 0 0; }
.page-query :deep(.order-card-head), .page-query :deep(.order-goods), .page-query :deep(.order-row) { gap: 12px; }
.page-query :deep(.order-no), .page-query :deep(.order-goods span:first-child), .page-query :deep(.order-row span:last-child) { min-width: 0; overflow-wrap: anywhere; }
.page-query :deep(.order-row > :first-child) { flex: none; }
.page-query :deep(.order-row > :last-child) { text-align: right; }
@media (max-width: 640px) {
    .query-form { grid-template-columns: minmax(0, 1fr); }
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
        return { tradeNo: '', password: '', loading: false, order: null };
    },
    created: function () {
        // 快捷填充最近的游客订单（下单时已记忆）
        var last = ShopUtil.lastGuestOrder();
        if (last) {
            this.tradeNo = last.trade_no;
            this.password = last.password;
            this.search();
        }
    },
    methods: {
        /** 游客凭订单号和查询密码取回订单，查询期间避免重复提交。 */
        search: async function () {
            if (this.loading) return;
            if (!this.tradeNo || !this.password) {
                ShopUtil.toast('请输入订单号和查询密码', 'info');
                return;
            }
            this.loading = true;
            try {
                this.order = await ShopAPI.post('order/query', { trade_no: this.tradeNo, password: this.password });
                // 凭证只跟随当前查询结果，不写入下载 URL。
                this.order.__password = this.password;
            } catch (e) {
                this.order = null;
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
    },
};
</script>
