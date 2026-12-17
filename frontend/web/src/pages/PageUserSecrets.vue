<template>
    <div class="user-page delivery-library">
        <section class="panel">
            <h3 class="panel-title">卡密库</h3>
            <p class="muted sm">这里保存已发货订单的卡密、文件和商家发货内容，退款中的订单和已退款订单不再显示。</p>
            <form class="chips delivery-search" @submit.prevent="load(1, keyword)">
                <input
                    v-model.trim="keyword"
                    class="input"
                    type="search"
                    aria-label="订单号或商品名"
                    placeholder="订单号或商品名"
                    maxlength="120"
                />
                <button class="btn btn-primary" type="submit">搜索</button>
            </form>
            <ui-loading v-if="loading" />
            <div v-else-if="loadError" role="alert">
                {{ loadError }} <button class="btn btn-sm" type="button" @click="load(page)">重试</button>
            </div>
            <ui-empty v-else-if="!list.length" :text="appliedKeyword ? '没有匹配的交付记录' : '暂无交付记录'" />
            <template v-else>
                <article v-for="item in list" :key="item.id" class="secret-box">
                    <div class="order-row delivery-heading">
                        <strong>{{ item.commodity_name }}{{ item.sku_name ? ' · ' + item.sku_name : '' }}</strong>
                        <span v-if="item.type === 'file'" class="badge badge-info">文件卡</span>
                        <span v-else-if="item.type === 'manual'" class="badge badge-muted">商家发货</span>
                        <span v-else class="badge badge-success">文本卡密</span>
                    </div>
                    <div class="muted sm delivery-meta">
                        <span>订单号：{{ item.trade_no }}</span>
                        <span v-if="item.purchase_time">{{ item.purchase_time }}</span>
                    </div>
                    <ui-delivery-content :delivery="item" :file="item.file" />
                </article>
                <ui-pagination :page="page" :limit="limit" :count="count" @change="load" />
            </template>
        </section>
    </div>
</template>

<script>
import UiDeliveryContent from '@/components/UiDeliveryContent.vue';
import { api as ShopAPI } from '@/core/api.js';

export default {
    name: 'page-user-secrets',
    components: { UiDeliveryContent },
    /** 翻页沿用上次提交的关键字，不让输入中的修改改变分页范围。 */
    data() {
        return {
            list: [], count: 0, page: 1, limit: 15, loading: true, loadError: '',
            keyword: '', appliedKeyword: '', requestId: 0,
        };
    },
    /** 每次进入都重新获取本人仍可查看的交付内容。 */
    created() {
        this.load(1);
    },
    methods: {
        /** 只接受最近一次搜索的响应，失败时清掉旧交付内容，不把请求异常显示成空库存。 */
        async load(page, keyword = this.appliedKeyword) {
            const requestId = ++this.requestId;
            this.page = page;
            this.appliedKeyword = keyword;
            this.loading = true;
            this.loadError = '';
            this.list = [];
            try {
                const result = await ShopAPI.get('user/secrets', { keyword, page, limit: this.limit });
                if (requestId !== this.requestId) return;
                this.list = result.list;
                this.count = result.count;
            } catch (error) {
                if (requestId === this.requestId) this.loadError = error.message || '交付记录加载失败';
            } finally {
                if (requestId === this.requestId) this.loading = false;
            }
        },
    },
};
</script>

<style scoped>
.delivery-search { margin-top: 12px; }
.delivery-search .input { min-width: 0; flex: 1; }
.delivery-heading, .delivery-meta { display: flex; align-items: center; justify-content: space-between; gap: 4px 10px; flex-wrap: wrap; }
.delivery-heading strong, .delivery-meta span { overflow-wrap: anywhere; }
.delivery-meta { margin: 2px 0 10px; }
</style>
