<!-- page-user-bill：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <h3 class="panel-title">余额流水</h3>
            <ui-loading v-if="loading"></ui-loading><ui-empty v-else-if="!list.length" text="暂无流水"></ui-empty>
            <table v-else class="table">
                <thead>
                    <tr>
                        <th>时间</th>
                        <th>说明</th>
                        <th>类型</th>
                        <th>金额</th>
                        <th>变动后余额</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="b in list" :key="b.id">
                        <td>{{ util.time(b.create_time) }}</td>
                        <td>{{ b.log }}</td>
                        <td>
                            <span class="badge" :class="b.type === 1 ? 'badge-success' : 'badge-warn'">{{
                                b.type === 1 ? '收入' : '支出'
                            }}</span>
                        </td>
                        <td :class="b.type === 1 ? 'in' : 'out'">
                            {{ b.type === 1 ? '+' : '-' }}¥{{ util.money(b.amount) }}
                        </td>
                        <td>¥{{ util.money(b.balance) }}</td>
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
 * 组件 page-user-bill
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-bill',
    data: function () {
        return { list: [], count: 0, page: 1, limit: 15, loading: true };
    },
    computed: {
        sceneText: function () {
            var map = {
                order: '购物支出',
                recharge: '充值',
                gift: '充值赠送',
                commission: '推广佣金',
                withdraw: '提现',
                withdraw_refund: '提现退回',
                adjust: '后台调整',
            };
            return function (s) {
                return map[s] || s;
            };
        },
    },
    created: function () {
        this.load(1);
    },
    methods: {
        load: async function (page) {
            this.page = page || 1;
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/bill', { page: this.page, limit: this.limit });
                this.list = res.list;
                this.count = res.count;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
    },
};
</script>
