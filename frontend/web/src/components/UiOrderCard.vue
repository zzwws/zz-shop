<template>
    <div class="panel order-card">
        <div class="order-card-head">
            <span class="order-no"
                >订单号：<b>{{ order.trade_no }}</b></span
            ><span class="badge" :class="'badge-' + st.cls">{{ st.text }}</span>
        </div>
        <div class="order-card-body">
            <div class="order-goods">
                <span>{{ order.commodity_name }}{{ order.sku_name ? ' · ' + order.sku_name : '' }}</span
                ><span class="muted">× {{ order.card_num }}</span>
            </div>
            <div class="order-row">
                <span class="muted">实付金额</span><span class="price">¥{{ util.money(order.pay_amount) }}</span>
            </div>
            <div v-if="order.pay_name" class="order-row">
                <span class="muted">支付方式</span><span>{{ order.pay_name }}</span>
            </div>
            <div v-if="Number(order.coupon_money) > 0" class="order-row">
                <span class="muted">优惠抵扣</span><span>-¥{{ util.money(order.coupon_money) }}</span>
            </div>
            <div class="order-row">
                <span class="muted">联系方式</span><span>{{ order.contact }}</span>
            </div>
            <div class="order-row">
                <span class="muted">下单时间</span><span>{{ util.time(order.create_time) }}</span>
            </div>
            <div v-if="order.pay_time" class="order-row">
                <span class="muted">支付时间</span><span>{{ util.time(order.pay_time) }}</span>
            </div>
            <div v-if="store.user && showPurchaseInfo && !purchaseData && order.trade_no" class="btn-row">
                <button class="btn btn-sm" type="button" :disabled="detailLoading" @click="loadPurchaseData">{{ detailLoading ? '加载中…' : '查看购买信息' }}</button>
            </div>
            <div v-if="purchaseData?.length" class="secret-box">
                <div class="secret-label">购买信息</div>
                <div v-for="field in purchaseData" :key="field.id" class="order-row purchase-field">
                    <span class="muted">{{ field.label }}</span><span>{{ field.value || (field.type === 'select' ? '未选择' : '未填写') }}</span>
                </div>
            </div>
            <div v-if="order.status === 2 && order.secret" class="secret-box">
                <div class="secret-label">卡密内容</div>
                <ui-delivery-content :delivery="order" />
            </div>
            <div v-if="order.status === 2 && order.files?.length" class="secret-box">
                <div class="secret-label">交付文件</div>
                <ui-delivery-content v-for="file in order.files" :key="file.id" :delivery="order" :file="file" />
            </div>
            <div v-if="order.status === 0 && showPay" class="btn-row">
                <button class="btn btn-primary" @click="continuePay">继续支付</button>
            </div>
        </div>
    </div>
</template>

<script>
import UiDeliveryContent from './UiDeliveryContent.vue';
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 ui-order-card
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'ui-order-card',
    components: { UiDeliveryContent },
    props: {
        order: {
            type: Object,
            required: true,
        },
        showPay: {
            type: Boolean,
            default: false,
        },
        showPurchaseInfo: {
            type: Boolean,
            default: false,
        },
    },
    emits: ['paid'],
    /** 列表仅在用户主动查看时读取单笔订单的购买信息。 */
    data() {
        return { purchaseData: this.order.purchase_data || null, detailLoading: false };
    },
    computed: {
        st: function () {
            return ShopUtil.orderStatus(this.order.status);
        },
    },
    methods: {
        /** 单笔详情按会员归属鉴权，避免列表批量下发买家填写内容。 */
        async loadPurchaseData() {
            if (this.detailLoading) return;
            this.detailLoading = true;
            try {
                const result = await ShopAPI.get('order/detail', { trade_no: this.order.trade_no });
                this.purchaseData = result.purchase_data || [];
                if (!this.purchaseData.length) ShopUtil.toast('该订单没有购买信息', 'info');
            } catch (error) {
                ShopUtil.toast(error.message || '购买信息加载失败', 'error');
            } finally {
                this.detailLoading = false;
            }
        },
        /** 继续支付时仍按原订单的会员归属或游客查单凭证校验。 */
        continuePay: async function () {
            const { trade_no, __identify = trade_no, __password = '' } = this.order;
            // 联系方式查单时补上本卡片订单号，同一联系方式有多笔订单也只续付当前这一笔。
            const sameIdentify = __identify === trade_no;
            const query = { identify: __identify, password: __password, trade_no: sameIdentify ? '' : trade_no };
            try {
                var res = await ShopAPI.post('order/pay', query);
                if (res.pay.type === 'url') {
                    location.href = res.pay.url;
                } else {
                    ShopUtil.toast('支付成功', 'success');
                    this.$emit('paid', { ...res.order, __identify, __password });
                }
            } catch (e) {
                if (!e.apiError) {
                    throw e;
                }
                ShopUtil.toast(e.message, 'error');
            }
        },
    },
};
</script>

<style scoped>
.purchase-field { gap: 12px; align-items: flex-start; }
.purchase-field span:last-child { white-space: pre-wrap; overflow-wrap: anywhere; text-align: right; min-width: 0; }
</style>
