/**
 * 前台应用工厂：路由注册 / 全局mixin / 初始化接口拉取 / 挂载
 * 主题机制：默认组件 + options.overrides 同名覆盖（后注册者胜出），
 * 主题入口（src/entries/{theme}.js）负责引入主题CSS并可覆盖任意组件
 */
import { createApp } from 'vue';
import { createRouter, createWebHashHistory } from 'vue-router';
import { api } from '../core/api.js';
import { store, util, watchSessionEpoch } from '../core/store.js';
import { applyThemeSettings } from '../core/theme.js';
import App from '../App.vue';

import UiToast from '../components/UiToast.vue';
import UiEmpty from '../components/UiEmpty.vue';
import UiLoading from '../components/UiLoading.vue';
import UiPagination from '../components/UiPagination.vue';
import OrderCard from '../components/UiOrderCard.vue';
import ShopHeader from '../components/ShopHeader.vue';
import ShopFooter from '../components/ShopFooter.vue';

import PageHome from '../pages/PageHome.vue';
import PageItem from '../pages/PageItem.vue';
import PageQuery from '../pages/PageQuery.vue';
import PageResult from '../pages/PageResult.vue';
import PageAuth from '../pages/PageAuth.vue';
import PageUser from '../pages/PageUser.vue';
import PageUserDashboard from '../pages/PageUserDashboard.vue';
import PageUserOrders from '../pages/PageUserOrders.vue';
import PageUserSecrets from '../pages/PageUserSecrets.vue';
import PageUserCoupons from '../pages/PageUserCoupons.vue';
import PageUserBill from '../pages/PageUserBill.vue';
import PageUserRecharge from '../pages/PageUserRecharge.vue';
import PageUserPromote from '../pages/PageUserPromote.vue';
import PageUserWithdraw from '../pages/PageUserWithdraw.vue';
import PageUserTickets from '../pages/PageUserTickets.vue';
import PageUserTicketDetail from '../pages/PageUserTicketDetail.vue';
import PageUserMessages from '../pages/PageUserMessages.vue';
import PageUserProfile from '../pages/PageUserProfile.vue';
import PageUserPassword from '../pages/PageUserPassword.vue';
import PageUserSecurity from '../pages/PageUserSecurity.vue';

/**
 * 创建并挂载前台应用
 * @param {Object} options overrides: 同名组件覆盖表（主题差异化入口）
 */
export function createShopApp(options = {}) {
    // 组件注册表：默认实现在前，主题覆盖在后（同名覆盖者胜出）
    const components = {
        'ui-toast': UiToast,
        'ui-empty': UiEmpty,
        'ui-loading': UiLoading,
        'ui-pagination': UiPagination,
        'ui-order-card': OrderCard,
        'shop-header': ShopHeader,
        'shop-footer': ShopFooter,
        'page-home': PageHome,
        'page-item': PageItem,
        'page-query': PageQuery,
        'page-result': PageResult,
        'page-auth': PageAuth,
        'page-user': PageUser,
        'page-user-dashboard': PageUserDashboard,
        'page-user-orders': PageUserOrders,
        'page-user-secrets': PageUserSecrets,
        'page-user-coupons': PageUserCoupons,
        'page-user-bill': PageUserBill,
        'page-user-recharge': PageUserRecharge,
        'page-user-promote': PageUserPromote,
        'page-user-withdraw': PageUserWithdraw,
        'page-user-tickets': PageUserTickets,
        'page-user-ticket-detail': PageUserTicketDetail,
        'page-user-messages': PageUserMessages,
        'page-user-profile': PageUserProfile,
        'page-user-password': PageUserPassword,
        'page-user-security': PageUserSecurity,
    };
    Object.assign(components, options.overrides || {});

    const routes = [
        { path: '/', component: components['page-home'] },
        { path: '/item/:id', component: components['page-item'] },
        { path: '/query', component: components['page-query'] },
        { path: '/order/result', component: components['page-result'] },
        { path: '/login', component: components['page-auth'] },
        {
            path: '/user',
            component: components['page-user'],
            children: [
                { path: '', component: components['page-user-dashboard'] },
                { path: 'orders', component: components['page-user-orders'] },
                { path: 'secrets', component: components['page-user-secrets'] },
                { path: 'coupons', component: components['page-user-coupons'] },
                { path: 'bill', component: components['page-user-bill'] },
                { path: 'recharge', component: components['page-user-recharge'] },
                { path: 'promote', component: components['page-user-promote'] },
                { path: 'withdraw', component: components['page-user-withdraw'] },
                { path: 'tickets', component: components['page-user-tickets'] },
                { path: 'tickets/:id', component: components['page-user-ticket-detail'] },
                { path: 'messages', component: components['page-user-messages'] },
                { path: 'profile', component: components['page-user-profile'] },
                { path: 'password', component: components['page-user-password'] },
                { path: 'security', component: components['page-user-security'] },
            ],
        },
        { path: '/:pathMatch(.*)*', component: components['page-home'] },
    ];

    const router = createRouter({
        history: createWebHashHistory(),
        routes,
        // 首页切换分类只更新筛选地址，保留选购区位置，避免每点一次都跳回横幅。
        scrollBehavior(to, from, savedPosition) {
            if (to.path === '/' && from.path === '/' && from.matched.length &&
                (to.query.category_id !== from.query.category_id || to.query.recommend !== from.query.recommend)) {
                return savedPosition || false;
            }
            return { top: 0 };
        },
    });

    // 未登录统一跳转：API层401时回调（保留回跳地址）
    store.onUnauthorized = () => {
        const current = router.currentRoute.value.fullPath;
        if (current.indexOf('/login') !== 0) {
            router.push({ path: '/login', query: { redirect: current } });
        }
    };

    let sessionCheck = 0;
    /** Cookie 已被其他标签改变时重新核对身份；切换账号必须丢弃旧页面的会员数据。 */
    async function syncSessionFromServer() {
        const check = ++sessionCheck;
        try {
            const { user } = await api.get('auth/me');
            if (check !== sessionCheck) return;
            if (store.ready && user?.id !== store.user?.id) {
                window.location.reload();
                return;
            }
            store.user = user;
        } catch {
            // 短时网络错误不视为退出；受保护接口仍会独立校验会话。
        }
    }
    store.onSessionEpochChanged = syncSessionFromServer;
    watchSessionEpoch();

    // 路由守卫：会员中心需登录
    router.beforeEach((to) => {
        // hash 站内跳转不会重新初始化应用，必须读取目标地址而不是上一页 location.hash。
        util.rememberInvite(to.fullPath);
        if (to.path.indexOf('/user') === 0 && !store.user && store.ready) {
            return { path: '/login', query: { redirect: to.fullPath } };
        }
        return true;
    });

    const app = createApp(App);

    // 组件注册（主题覆盖的同名组件以覆盖版为准）
    Object.keys(components).forEach((name) => {
        app.component(name, components[name]);
    });

    // 首页横幅组件槽位：默认无横幅，主题入口可通过 options.hero 提供自己的实现
    app.provide('shopHero', options.hero || null);

    // 全局mixin：所有组件可直接使用 store / util；API挂到原型
    app.mixin({
        computed: {
            store: () => store,
            util: () => util,
        },
    });
    app.config.globalProperties.$api = api;

    // 先恢复登录态再安装路由，否则初始导航可能在守卫启用前进入会员中心。
    // 初始化：站点信息 + 登录态，完成后应用模板设置并放行路由守卫
    (async () => {
        try {
            const init = await api.get('index/init');
            store.site = init.site;
            store.themeSettings = init.theme_settings || {};
            store.categories = init.categories || [];
            store.pays = init.pays || [];
            store.rechargePays = (init.pays || []).filter((p) => p.type === 1);
        } catch (e) {
            /* 初始化失败页面仍可渲染骨架 */
        }
        // 邀请码与登录态请求独立：临时网络异常时进入注册页也不能丢失商品推广来源。
        util.rememberInvite();
        try {
            const me = await api.get('auth/me');
            store.user = me.user;
        } catch (e) {
            /* 未登录 */
        }
        applyThemeSettings(store);
        store.ready = true;
        app.use(router);
        app.mount('#app');
    })();
}
