<!-- page-user：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <section v-if="store.user" class="container page-user">
        <aside class="user-aside panel">
            <div class="user-card">
                <img v-if="store.user.avatar" class="avatar big" :src="store.user.avatar" alt="会员头像" style="object-fit: cover" />
                <span v-else class="avatar big">{{ (store.user.username || '?').slice(0, 1).toUpperCase() }}</span>
                <div>
                    <div class="user-name">{{ store.user.username }}</div>
                    <div class="muted sm">{{ store.userLevelName }}</div>
                </div>
            </div>
            <nav class="user-nav">
                <router-link
                    v-for="n in navs"
                    :key="n.path"
                    :to="n.path"
                    class="user-nav-link"
                    :class="{ active: isActive(n) }"
                    >{{ n.label
                    }}<span
                        v-if="n.badge && store.userMeta && store.userMeta[n.badge] > 0"
                        class="badge badge-danger"
                        >{{ store.userMeta[n.badge] }}</span
                    ></router-link
                >
            </nav>
        </aside>
        <div class="user-content"><router-view @refresh-meta="refreshMeta"></router-view></div>
    </section>
</template>

<script>
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user',
    data: function () {
        return { navs: [] };
    },
    created: function () {
        this.navs = [
            { path: '/user', label: '我的主页', exact: true },
            { path: '/user/orders', label: '我的订单' },
            { path: '/user/secrets', label: '卡密库' },
            { path: '/user/coupons', label: '我的优惠券' },
            { path: '/user/recharge', label: '余额充值' },
            { path: '/user/bill', label: '余额流水' },
            { path: '/user/promote', label: '推广返佣' },
            { path: '/user/withdraw', label: '余额提现' },
            { path: '/user/tickets', label: '我的工单', badge: 'ticket' },
            { path: '/user/messages', label: '站内消息', badge: 'message' },
            { path: '/user/profile', label: '个人资料' },
            { path: '/user/password', label: '修改密码' },
            { path: '/user/security', label: '安全中心' },
        ];
        this.refreshMeta();
    },
    methods: {
        refreshMeta: async function () {
            try {
                var res = await ShopAPI.get('user/dashboard');
                this.store.userMeta = { ticket: res.ticket_unread, message: res.message_unread };
            } catch (e) {
                /* 静默 */
            }
        },
        /** 侧栏导航高亮：exact 精确匹配（/user 主页），其余前缀匹配（覆盖 /user/orders 等子页） */
        isActive: function (n) {
            return n.exact ? this.$route.path === n.path : this.$route.path.indexOf(n.path) === 0;
        },
    },
};
</script>
