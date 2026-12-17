<!-- shop-header：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <header class="shop-header">
        <div class="header-inner">
            <router-link to="/" class="brand"
                ><span v-if="store.site.logo_image && failedLogo !== store.site.logo_image" class="brand-logo"><img :src="store.site.logo_image" alt="" @error="failedLogo = store.site.logo_image" /></span
                ><span class="brand-name">{{ store.site.shop_name }}</span></router-link
            >
            <nav class="header-nav">
                <router-link to="/" class="nav-link">首页</router-link
                ><router-link to="/query" class="nav-link">订单查询</router-link>
            </nav>
            <form class="header-search" role="search" @submit.prevent="search">
                <input class="input" v-model.trim="keyword" type="search" aria-label="搜索商品" placeholder="搜索商品，按回车查看" />
            </form>
            <div class="header-right">
                <slot name="actions"></slot
                ><a
                    v-if="store.site.service_url"
                    class="nav-link"
                    :href="store.site.service_url"
                    target="_blank"
                    rel="noopener"
                    >客服</a
                ><template v-if="isLogin"
                    ><router-link to="/user" class="nav-link user-entry"
                        ><span class="avatar">{{ (store.user.username || '?').slice(0, 1).toUpperCase() }}</span
                        >{{ store.user.username }}</router-link
                    ><a class="nav-link" @click.prevent="logout">退出</a></template
                ><template v-else
                    ><router-link class="btn btn-ghost btn-sm" :to="{ path: '/login', query: { tab: 'login' } }"
                        >登录</router-link
                    ><router-link v-if="store.site.registered" class="btn btn-primary btn-sm" :to="{ path: '/login', query: { tab: 'register' } }"
                        >注册</router-link
                    ></template
                >
            </div>
        </div>
    </header>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 shop-header
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'shop-header',
    /** 仅记录失效地址，后台更换 Logo 后可重新加载。 */
    data: function () {
        return { keyword: '', failedLogo: '' };
    },
    computed: {
        isLogin: function () {
            return !!this.store.user;
        },
    },
    methods: {
        search: function () {
            this.$router.push({ path: '/', query: { keyword: this.keyword || undefined } });
        },
        logout: async function () {
            try {
                await ShopAPI.post('auth/logout');
            } catch (e) {
                // 网络失败不代表服务端已吊销凭据，保留状态并提示重试。
                if (e.code !== 401) {
                    ShopUtil.toast('无法确认退出，请重试', 'error');
                    return;
                }
            }
            this.store.user = null;
            ShopUtil.toast('已退出登录', 'success');
            this.$router.push('/');
        },
    },
};
</script>
