<template>
    <div class="shop-app">
        <ui-toast></ui-toast>
        <shop-header></shop-header>
        <!-- 首页横幅：主题可通过 createShopApp 的 hero 选项提供（如 cloud 的标语横幅） -->
        <component :is="hero" v-if="hero && isHome"></component>
        <router-view :key="$route.fullPath"></router-view>
        <shop-footer></shop-footer>
    </div>
</template>

<script>
/**
 * 前台应用根组件：toast层 + 页头 + 首页横幅槽位 + 路由出口 + 页脚
 * 页头/页脚为可被主题覆盖的组件（见 createShopApp overrides）
 */
export default {
    name: 'ShopApp',
    inject: {
        hero: { from: 'shopHero', default: null },
    },
    computed: {
        /** 仅首页显示横幅，其余页面直接进内容 */
        isHome() {
            return this.$route.path === '/';
        },
    },
};
</script>
