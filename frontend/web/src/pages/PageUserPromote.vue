<!-- page-user-promote：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <ui-loading v-if="loading"></ui-loading
        ><template v-else-if="info"
            ><div class="panel">
                <h3 class="panel-title">推广返佣</h3>
                <div class="stat-grid">
                    <div class="stat-tile">
                        <div class="stat-label">我的佣金比例</div>
                        <div class="stat-value">{{ info.commission_rate }}%</div>
                    </div>
                    <div class="stat-tile">
                        <div class="stat-label">邀请人数</div>
                        <div class="stat-value">{{ info.downline_count }}</div>
                    </div>
                    <div class="stat-tile">
                        <div class="stat-label">累计佣金</div>
                        <div class="stat-value">¥{{ util.money(info.commission_total) }}</div>
                    </div>
                </div>
                <div class="field">
                    <label class="field-label">我的邀请码</label>
                    <div class="input-group">
                        <input class="input" :value="info.invite_code" readonly /><button class="btn" @click="copyLink">
                            复制邀请链接
                        </button>
                    </div>
                </div>
                <div class="muted sm">
                    把邀请链接分享给好友，好友注册后购买商品，您将按当前等级的佣金比例获得返佣，佣金直接进入账户余额。
                </div>
            </div>
            <div v-if="info.children.length" class="panel">
                <h3 class="panel-title">我的邀请</h3>
                <table class="table">
                    <thead>
                        <tr>
                            <th>会员</th>
                            <th>注册时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in info.children" :key="c.id">
                            <td>{{ c.username }}</td>
                            <td>{{ util.time(c.create_time) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div></template
        >
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-promote
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-promote',
    data: function () {
        return { info: null, loading: true };
    },
    created: async function () {
        try {
            this.info = await ShopAPI.get('user/promote');
        } catch (e) {
            if (e.apiError) {
                ShopUtil.toast(e.message, 'error');
            }
        }
        this.loading = false;
    },
    methods: {
        copyLink: async function () {
            var ok = await ShopUtil.copyText(this.info.invite_url);
            ShopUtil.toast(ok ? '邀请链接已复制' : '复制失败，请手动复制', ok ? 'success' : 'error');
        },
    },
};
</script>
