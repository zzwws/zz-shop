<!-- page-user-dashboard：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="dash">
        <ui-loading v-if="loading"></ui-loading
        ><template v-else-if="info"
            ><div class="stat-grid">
                <div class="stat-tile">
                    <div class="stat-label">账户余额</div>
                    <div class="stat-value">¥{{ util.money(info.balance) }}</div>
                </div>
                <div class="stat-tile">
                    <div class="stat-label">累计成长值</div>
                    <div class="stat-value">{{ util.money(info.total_recharge) }}</div>
                </div>
                <div class="stat-tile">
                    <div class="stat-label">当前等级</div>
                    <div class="stat-value">{{ info.level }}</div>
                </div>
                <div class="stat-tile">
                    <div class="stat-label">累计成交订单</div>
                    <div class="stat-value">{{ info.order_count }}</div>
                </div>
            </div>
            <div class="dash-tip">
                今日已成交 {{ info.today_order_count }} 单，合计 ¥{{ util.money(info.today_order_amount) }}
            </div></template
        >
    </div>
</template>

<script>
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-dashboard
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-dashboard',
    data: function () {
        return { info: null, loading: true };
    },
    created: async function () {
        try {
            this.info = await ShopAPI.get('user/dashboard');
        } catch (e) {
            /* 全局已处理401 */
        }
        this.loading = false;
    },
};
</script>
