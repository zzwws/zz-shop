<template>
    <div class="user-page order-records">
        <section class="panel" aria-label="筛选我的订单">
            <div class="chips" role="group" aria-label="订单状态">
                <button
                    v-for="status in [-1, 0, 1, 2, 3, 4, 5]"
                    :key="status"
                    type="button"
                    class="chip"
                    :class="{ active: applied.status === status }"
                    :aria-pressed="applied.status === status"
                    @click="load(1, { ...applied, status })"
                >{{ status === -1 ? '全部' : util.orderStatus(status).text }}</button>
            </div>
            <form class="order-filters" @submit.prevent="search">
                <label class="order-number">
                    <span class="field-label">订单号</span>
                    <input v-model.trim="draft.trade_no" class="input" type="text" inputmode="numeric" maxlength="18" pattern="[0-9]{1,18}" placeholder="完整或部分订单号" />
                </label>
                <label>
                    <span class="field-label">下单日期（起）</span>
                    <input v-model="draft.start_date" class="input" type="date" />
                </label>
                <label>
                    <span class="field-label">下单日期（止）</span>
                    <input v-model="draft.end_date" class="input" type="date" />
                </label>
                <div class="filter-actions">
                    <button class="btn btn-primary" type="submit">查询</button>
                    <button class="btn" type="button" @click="reset">重置</button>
                </div>
            </form>
            <div class="export-row">
                <span class="muted sm" aria-live="polite">
                    <template v-if="!canExport">待支付和已关闭订单不属于购买记录，无法导出。</template>
                    <template v-else-if="hasChanges">条件已修改，请点击查询。导出仍按上次查询结果筛选。</template>
                    <template v-else>仅导出符合条件的已付款订单（含退款），每次最多 5000 条。</template>
                </span>
                <button class="btn btn-sm btn-ghost" type="button" :disabled="!canExport || loading || exporting || !count" @click="exportCsv">
                    {{ exporting ? '导出中…' : '导出购买记录' }}
                </button>
            </div>
        </section>
        <ui-loading v-if="loading"></ui-loading>
        <div v-else-if="loadError" class="panel" role="alert">
            {{ loadError }} <button class="btn btn-sm" type="button" @click="load(page)">重试</button>
        </div>
        <ui-empty v-else-if="!list.length" text="没有符合条件的订单"></ui-empty>
        <template v-else>
            <ui-order-card v-for="order in list" :key="order.trade_no" :order="order" :show-pay="true" :show-purchase-info="true" @paid="load(page)"></ui-order-card>
            <ui-pagination :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
        </template>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/** 每次重置都创建独立的输入对象，避免编辑中的内容影响已应用筛选。 */
function emptyFilters() {
    return { trade_no: '', start_date: '', end_date: '' };
}

export default {
    name: 'page-user-orders',
    /** 列表、分页和下载只读取 applied，表单只修改 draft。 */
    data() {
        return {
            list: [], count: 0, page: 1, limit: 10, loading: true, exporting: false, loadError: '', requestId: 0,
            draft: emptyFilters(), applied: { status: -1, ...emptyFilters() },
        };
    },
    computed: {
        /** 全部状态下由服务端取已付款子集；未成交标签不提供下载。 */
        canExport() {
            return [-1, 1, 2, 4, 5].includes(this.applied.status);
        },
        /** 提醒用户尚未提交的编辑不会改变导出范围。 */
        hasChanges() {
            return Object.keys(this.draft).some((key) => this.draft[key] !== this.applied[key]);
        },
    },
    /** 进入会员订单页时显示全部状态。 */
    created() {
        this.load(1);
    },
    methods: {
        /** 查询保留当前状态，从第一页开始，日期按站点时区由后端解释。 */
        search() {
            const { start_date, end_date } = this.draft;
            if (start_date && end_date && start_date > end_date) {
                ShopUtil.toast('开始日期不能晚于结束日期', 'error');
                return;
            }
            this.load(1, { status: this.applied.status, ...this.draft });
        },
        /** 同时还原状态标签和表单，防止空输入框下仍保留隐藏条件。 */
        reset() {
            this.draft = emptyFilters();
            this.load(1, { status: -1, ...this.draft });
        },
        /** 快速切换状态时只接受最后一次查询，失败时也不允许导出上一批数据。 */
        async load(page, filters = this.applied) {
            const requestId = ++this.requestId;
            this.applied = filters;
            this.page = page;
            this.loading = true;
            this.loadError = '';
            this.count = 0;
            try {
                const result = await ShopAPI.get('order/mine', { ...filters, page, limit: this.limit });
                if (requestId !== this.requestId) return;
                this.list = result.list;
                this.count = result.count;
            } catch (error) {
                if (requestId === this.requestId) this.loadError = error.message || '订单加载失败';
            } finally {
                if (requestId === this.requestId) this.loading = false;
            }
        },
        /** 导出沿用已应用的查询条件，不传分页参数，也不读取尚未提交的输入。 */
        async exportCsv() {
            if (!this.canExport || this.loading || this.exporting || !this.count) return;
            this.exporting = true;
            try {
                const blob = await ShopAPI.download('order/export', this.applied);
                const url = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = url;
                link.download = '购买记录_' + new Date().toISOString().slice(0, 10).replace(/-/g, '') + '.csv';
                link.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            } catch (error) {
                ShopUtil.toast(error.message || '导出失败', 'error');
            } finally {
                this.exporting = false;
            }
        },
    },
};
</script>

<style scoped>
.order-records .chips { margin-bottom: 14px; }
.order-filters {
    display: grid;
    grid-template-columns: minmax(0, 1fr) repeat(2, minmax(150px, 0.7fr)) auto;
    align-items: end;
    gap: 10px;
}
.order-filters label, .order-filters .input { min-width: 0; }
.order-filters .input, .filter-actions .btn { height: 40px; }
.order-filters input[type='date'] { padding: 6px 9px; font-family: inherit; }
body[data-mode='dark'] .order-filters input[type='date'] { color-scheme: dark; }
.filter-actions, .export-row { display: flex; gap: 8px; }
.export-row { margin-top: 14px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
.export-row .btn { margin-left: auto; }
.order-records :deep(.order-card-head) { flex-wrap: wrap; gap: 6px; }
@media (max-width: 990px) {
    .order-filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .order-number, .filter-actions { grid-column: 1 / -1; }
    .filter-actions .btn { flex: 1; }
}
@media (max-width: 370px) {
    .order-filters { grid-template-columns: minmax(0, 1fr); }
}
</style>
