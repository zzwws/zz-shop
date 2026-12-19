<!-- page-result：下单/支付回跳结果页，按 order_no 取回订单并展示（兼容旧的 trade_no / out_trade_no 链接） -->
<template>
    <section class="container page-result">
        <ui-loading v-if="loading"></ui-loading
        ><template v-else-if="order"
            ><div class="result-tip">
                <span class="result-icon success">✓</span
                ><span>{{ tipTitle }}</span
                ><span class="muted">{{ tipDesc }}</span>
            </div>
            <ui-order-card :order="order" :show-pay="true" @paid="onPaid"></ui-order-card></template
        ><ui-empty v-else :text="emptyTip"></ui-empty>
        <div class="btn-row center">
            <router-link class="btn" to="/">继续购物</router-link
            ><router-link class="btn btn-ghost" to="/query">订单查询</router-link>
        </div>
    </section>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/** 重复的查询键在 vue-router 里是数组，这里展开成去空后的候选值。 */
function queryCandidates(value) {
    const list = Array.isArray(value) ? value : [value];
    return list
        .filter((item) => item !== undefined && item !== null)
        .map((item) => String(item).trim())
        .filter((item) => item !== '');
}

/**
 * 组件 page-result
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-result',
    data: function () {
        return { order: null, loading: true, emptyTip: '订单不存在或未支付' };
    },
    computed: {
        /** 订单状态对应的结果提示，避免把退款中/已退款订单也说成支付成功。 */
        statusView: function () {
            const status = Number(this.order && this.order.status);
            if (status === 1 || status === 2) {
                return { title: '支付成功', desc: '请保存好订单号，查询时凭联系方式或查询密码查看卡密' };
            }
            if (status === 3) {
                return { title: '订单已关闭', desc: '订单已关闭，如需购买请重新下单' };
            }
            if (status === 4) {
                return { title: '退款处理中', desc: '订单正在退款处理，请留意订单状态' };
            }
            if (status === 5) {
                return { title: '订单已退款', desc: '该订单已完成退款，卡密不再提供' };
            }
            return { title: '订单已提交', desc: '订单尚未完成支付，可继续支付，或到订单查询页查看' };
        },
        /** 结果页主标题。 */
        tipTitle: function () {
            return this.statusView.title;
        },
        /** 结果页副标题。 */
        tipDesc: function () {
            return this.statusView.desc;
        },
    },
    created: function () {
        this.load();
    },
    methods: {
        /**
         * 从路由参数解析本系统订单号：
         * - order_no 为当前参数，不与网关回传字段重名；
         * - out_trade_no 兼容旧链接与易支付回跳（网关会原样回传本系统订单号），优先读取；
         * - trade_no 兼容旧链接，但网关回跳时重复键会变成数组（第二个是平台流水号），
         *   因此先匹配本机记住的游客订单，再取本系统订单号规则（18 位、首位非 0 数字）。
         */
        resolveTradeNo: function (query) {
            const direct = queryCandidates(query.order_no);
            if (direct.length) return direct[0];
            const outsourced = queryCandidates(query.out_trade_no);
            if (outsourced.length) return outsourced[0];
            const tradeNos = queryCandidates(query.trade_no);
            if (tradeNos.length <= 1) return tradeNos[0] || '';
            const remembered = tradeNos.find((value) => !!ShopUtil.findGuestOrder(value));
            if (remembered) return remembered;
            return tradeNos.find((value) => /^[1-9]\d{17}$/.test(value)) || tradeNos[0];
        },
        load: async function () {
            const query = this.$route.query;
            const tradeNo = this.resolveTradeNo(query);
            if (!tradeNo) {
                this.loading = false;
                this.emptyTip = '缺少订单号';
                return;
            }
            // 支付回跳只从本机记忆读查询密码，不从 URL 读取；订单号本身即可定位订单。
            const remembered = ShopUtil.findGuestOrder(tradeNo);
            const password = remembered?.password || '';
            try {
                if (this.store.user) {
                    try {
                        this.order = await ShopAPI.post('order/detail', { trade_no: tradeNo });
                        return;
                    } catch (e) {
                        // 游客下单后登录，仍可按订单号（必要时补密码）取回该游客订单。
                        if (e.code !== -1) throw e;
                    }
                }
                const order = await ShopAPI.post('order/query', { identify: tradeNo, password });
                this.order = { ...order, __identify: tradeNo, __password: password };
            } catch (e) {
                // 自设密码的订单缺少密码：引导到查单页补填，不当作订单不存在。
                if (e.code === 428) {
                    this.emptyTip = '请到订单查询页填写该订单的查询密码';
                    return;
                }
                if (e.apiError) {
                    this.emptyTip = e.message || '订单不存在或未支付';
                    ShopUtil.toast(e.message, 'error');
                }
            } finally {
                this.loading = false;
            }
        },
        /** 支付完成后替换为最新订单。 */
        onPaid: function (order) {
            this.order = order;
        },
    },
};
</script>
