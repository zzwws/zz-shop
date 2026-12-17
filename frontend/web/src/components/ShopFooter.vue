<!-- shop-footer：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <footer class="shop-footer">
        <div class="footer-inner">
            <span>© {{ new Date().getFullYear() }} {{ store.site.shop_name }}</span
            ><span v-if="store.site.service_qq">客服QQ：{{ store.site.service_qq }}</span
            ><span v-if="store.site.service_url"
                ><a :href="store.site.service_url" target="_blank" rel="noopener">在线客服</a></span
            >
        </div>
    </footer>
</template>

<script>
/**
 * 组件 shop-footer
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'shop-footer',
};
</script>
