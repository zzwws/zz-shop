<template>
    <main class="container page-home">
        <section v-if="store.site.notice" class="panel notice" aria-labelledby="shop-notice-title">
            <h2 id="shop-notice-title" class="notice-heading">
                <span class="notice-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 10v4h4l8 4V6l-8 4H4Zm4 4 2 5h2m7-9 2-2m-2 6 2 2" />
                    </svg>
                </span>
                店铺公告
            </h2>
            <UiRichText class="notice-body rich" :html="store.site.notice" />
        </section>
        <section class="catalog-panel" aria-labelledby="shop-catalog-title">
            <div class="catalog-heading">
                <div class="catalog-heading-text">
                    <h2 id="shop-catalog-title" class="panel-title" tabindex="-1">选购商品</h2>
                    <span v-if="!loading && !loadError" class="catalog-caption" role="status">共 {{ count }} 件</span>
                </div>
                <form class="toolbar" role="search" aria-label="商品列表搜索" @submit.prevent="load(1)">
                    <div class="catalog-search">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="5.5" /><path d="m15 15 4 4" /></svg>
                        <input class="input search-input" v-model.trim="keyword" type="search" aria-label="商品关键词" placeholder="搜索商品名称" />
                    </div>
                    <button class="btn" type="submit">搜索</button>
                </form>
            </div>
            <div class="catalog-layout">
                <aside class="chips-wrap" aria-label="商品分类">
                    <div class="category-heading">商品分类</div>
                    <div class="chips">
                        <button
                            v-for="category in categories"
                            :key="category.id"
                            type="button"
                            class="chip"
                            :class="{ active: categoryId === category.id && !onlyRecommend }"
                            :aria-pressed="categoryId === category.id && !onlyRecommend"
                            @click="selectCategory(category.id)"
                        >
                            {{ category.name }}
                        </button>
                        <button type="button" class="chip" :class="{ active: onlyRecommend }" :aria-pressed="onlyRecommend" @click="selectCategory(0, true)">
                            推荐
                        </button>
                    </div>
                </aside>
                <div class="catalog-results">
                    <ui-loading v-if="loading"></ui-loading>
                    <ui-empty v-else-if="!list.length" :text="loadError || '暂无符合条件的商品'">
                        <button v-if="loadError" class="btn btn-sm catalog-retry" type="button" @click="load(page)">重新加载</button>
                    </ui-empty>
                    <div v-else class="goods-grid">
                        <router-link v-for="goods in list" :key="goods.id" :to="'/item/' + goods.id" class="goods-card">
                            <div class="goods-overview">
                                <div class="goods-cover">
                                    <img v-if="goods.cover && failedCovers[goods.id] !== goods.cover" :src="goods.cover" alt="" loading="lazy" @error="rememberFailedCover(goods)" />
                                    <div v-else class="goods-cover-empty"><voucher-icon /></div>
                                </div>
                                <div class="goods-info">
                                    <h3 class="goods-title" :title="goods.name">{{ goods.name }}</h3>
                                    <div class="goods-tags">
                                        <span class="badge" :class="goods.delivery_way === 0 ? 'badge-success' : 'badge-info'">
                                            {{ goods.delivery_way === 0 ? '自动发货' : '人工发货' }}
                                        </span>
                                        <span v-if="goods.seckill" class="badge badge-danger">秒杀</span>
                                        <span v-else-if="goods.recommend" class="badge badge-primary">推荐</span>
                                        <span v-if="goods.stock === 0 && !goods.stock_hidden" class="badge badge-muted">已售罄</span>
                                        <span v-for="(tag, index) in goods.tags" :key="index" class="tag" :style="tagStyle(tag)">{{ tag.text }}</span>
                                    </div>
                                </div>
                            </div>
                            <div class="goods-bottom">
                                <div v-if="goods.price != null" class="price">
                                    <span><i>¥</i><b>{{ util.money(goods.price) }}</b><small v-if="goods.sku_mode">起</small></span>
                                    <s v-if="goods.origin_price">¥{{ util.money(goods.origin_price) }}</s>
                                </div>
                                <span v-else class="muted sm">暂无启用规格</span>
                                <div class="goods-meta">
                                    <span v-if="!goods.stock_hidden">{{ goods.stock < 0 ? '库存充足' : '库存 ' + goods.stock }}</span>
                                    <span>已售 {{ goods.sales }}</span>
                                </div>
                                <svg class="goods-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-5-5 5 5-5 5" /></svg>
                            </div>
                        </router-link>
                    </div>
                    <ui-pagination v-if="!loading" :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
                </div>
            </div>
        </section>
    </main>
</template>

<style scoped>
.page-home > .notice {
    background-color: var(--glass);
    background-color: color-mix(in srgb, var(--glass) 93%, var(--accent));
}
.notice-heading { display: flex; align-items: center; gap: 10px; margin: 0; color: var(--ink); font-size: 16px; line-height: 1.4; }
.notice-icon { display: grid; place-items: center; width: 30px; height: 30px; flex: none; border-radius: 6px; color: var(--accent); background: var(--accent-soft); }
.notice-icon svg { width: 18px; height: 18px; }
.notice-body { margin-top: 8px; }
.catalog-search { display: flex; position: relative; flex: 1; min-width: 0; }
.catalog-search svg { position: absolute; top: 50%; left: 11px; width: 17px; height: 17px; transform: translateY(-50%); color: var(--ink-med); pointer-events: none; }
.catalog-search .search-input { padding-left: 34px; min-width: 0; }
.catalog-retry { margin-top: 14px; }
.goods-info { min-width: 0; }
.goods-cover-empty svg { width: 42px; height: 42px; flex: none; }
.goods-arrow { width: 16px; height: 16px; flex: none; }
.chip { font-family: inherit; }
</style>

<script>
import UiRichText from '@/components/UiRichText.vue';
import VoucherIcon from '@/components/VoucherIcon.vue';
import { api as ShopAPI } from '@/core/api.js';

export default {
    name: 'page-home',
    components: { UiRichText, VoucherIcon },
    /** 请求序号随页面保存，快速筛选时只应用最新的结果。 */
    data() {
        return {
            list: [],
            count: 0,
            page: 1,
            limit: 24,
            loading: true,
            loadError: '',
            listRequestId: 0,
            categoryId: 0,
            linkedCategoryName: '',
            keyword: '',
            onlyRecommend: false,
            failedCovers: {},
        };
    },
    computed: {
        /** 父分类可浏览整组商品，子分类也提供独立筛选入口。 */
        categories() {
            const categories = [
                { id: 0, name: '全部商品' },
                ...this.store.categories.flatMap((parent) => [
                    { id: Number(parent.id), name: parent.name },
                    ...(parent.children || []).map((child) => ({
                        id: Number(child.id),
                        name: `${parent.name} / ${child.name}`,
                    })),
                ]),
            ];
            // 分享链接只在当前页补充选中的分类，不改动全站公开导航。
            if (this.linkedCategoryName && !categories.some((item) => item.id === this.categoryId)) {
                categories.splice(1, 0, { id: this.categoryId, name: this.linkedCategoryName });
            }
            return categories;
        },
    },
    /** 直达链接先确定分类再加载，不能在确认分类前短暂显示全店商品。 */
    created() {
        const { keyword, category_id, recommend } = this.$route.query;
        this.keyword = String(keyword || '');
        this.categoryId = category_id === undefined ? 0 :
            (typeof category_id === 'string' && /^[1-9]\d{0,9}$/.test(category_id) ? Number(category_id) : -1);
        this.onlyRecommend = !this.categoryId && recommend === '1';
        this.load(1);
    },
    methods: {
        /** 只展示最近一次筛选结果，避免快速切换时旧请求覆盖新请求。 */
        async load(page) {
            const requestId = ++this.listRequestId;
            this.page = page || 1;
            this.loading = true;
            this.loadError = '';
            try {
                const result = await ShopAPI.get('shop/list', {
                    category_id: this.categoryId || '',
                    keyword: this.keyword,
                    recommend: this.onlyRecommend ? 1 : '',
                    page: this.page,
                    limit: this.limit,
                });
                if (requestId === this.listRequestId) {
                    this.list = result.list;
                    this.count = result.count;
                    this.linkedCategoryName = result.category_name || '';
                }
            } catch (error) {
                if (requestId === this.listRequestId) {
                    this.list = [];
                    this.count = 0;
                    this.loadError = error.message || '商品加载失败，请重试';
                }
            } finally {
                if (requestId === this.listRequestId) this.loading = false;
            }
        },
        /** 保持地址和所选分类一致，离开直达分类后刷新或分享不会再打开它。 */
        selectCategory(id, recommend = false) {
            const query = {
                ...this.$route.query,
                category_id: id || undefined,
                recommend: recommend ? '1' : undefined,
                keyword: this.keyword || undefined,
            };
            const target = { path: '/', query };
            if (this.$router.resolve(target).fullPath === this.$route.fullPath) {
                this.load(1);
                return;
            }
            this.$router.replace(target);
        },
        /** 封面加载失败时使用相同的商品图标；后台换图后仍可加载新地址。 */
        rememberFailedCover(goods) {
            this.failedCovers[goods.id] = goods.cover;
        },
        /** 复用商品已配置的标签颜色，缺省时使用中性色。 */
        tagStyle(tag) {
            const color = tag.color || '#8b909e';
            return { background: color + '1a', color };
        },
    },
};
</script>
