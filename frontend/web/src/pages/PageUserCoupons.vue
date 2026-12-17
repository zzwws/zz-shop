<template>
    <div class="user-page">
        <section class="panel">
            <h3 class="panel-title">我的优惠券</h3>
            <p class="muted sm">商家定向发放的优惠券。下单时在商品页输入券码即可抵扣；全场共享券不在此列表。</p>
            <ui-loading v-if="loading"></ui-loading>
            <ui-empty v-else-if="!list.length" text="暂无优惠券"></ui-empty>
            <template v-else>
                <div v-for="item in list" :key="item.id" class="secret-box">
                    <div class="order-row">
                        <strong>{{ item.mode === 1 ? '单价 ' + item.money + '% 抵扣' : '¥' + util.money(item.money) + ' 抵扣' }}</strong>
                        <span class="muted sm">{{ item.used ? '已使用' : (item.unusable || '可用') }}</span>
                    </div>
                    <p class="muted sm">券码：<b>{{ item.code }}</b> · {{ item.scope }} · 有效期：{{ item.expire_time }}</p>
                    <button v-if="!item.used" class="btn btn-sm" type="button" @click="copy(item)">复制券码</button>
                </div>
                <ui-pagination :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
            </template>
        </section>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-coupons：会员被定向发放的优惠券列表
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-coupons',
    data: function () {
        return { list: [], loading: true, page: 1, limit: 15, count: 0 };
    },
    created: function () {
        this.load();
    },
    methods: {
        /** 按页读取会员自己的券，避免持券多于首屏时无法查看。 */
        load: async function (page) {
            this.page = page || 1;
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/coupons', { page: this.page, limit: this.limit });
                this.list = res.list;
                this.count = res.count;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        copy: async function (item) {
            var ok = await ShopUtil.copyText(item.code || '');
            ShopUtil.toast(ok ? '券码已复制' : '复制失败，请手动选择复制', ok ? 'success' : 'error');
        },
    },
};
</script>
