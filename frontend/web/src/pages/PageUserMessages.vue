<!-- page-user-messages：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <h3 class="panel-title">站内消息</h3>
            <ui-loading v-if="loading"></ui-loading><ui-empty v-else-if="!list.length" text="暂无消息"></ui-empty>
            <div v-else class="msg-list">
                <div v-for="m in list" :key="m.id" class="msg-item msg-user" @click="open(m)">
                    <div class="msg-meta">
                        <span :class="{ bold: !m.read }">{{ m.title }}</span
                        ><span class="muted sm">{{ util.time(m.create_time) }}</span>
                    </div>
                    <UiRichText v-if="active === m.id" class="msg-bubble" :html="m.content_html" :text="m.content" @click.stop />
                    <span v-if="!m.read" class="badge badge-danger">未读</span>
                </div>
            </div>
            <ui-pagination :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
        </div>
    </div>
</template>

<script>
import UiRichText from '@/components/UiRichText.vue';
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-messages
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-messages',
    components: { UiRichText },
    data: function () {
        return { list: [], count: 0, page: 1, limit: 15, loading: true, active: 0 };
    },
    created: function () {
        this.load(1);
    },
    methods: {
        load: async function (page) {
            this.page = page || 1;
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/messages', { page: this.page, limit: this.limit });
                this.list = res.list;
                this.count = res.count;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        open: async function (m) {
            // 点开即读并展开正文
            this.active = this.active === m.id ? 0 : m.id;
            if (!m.read) {
                try {
                    await ShopAPI.post('user/messageRead', { id: m.id });
                    m.read = true;
                } catch (e) {
                    /* 静默 */
                }
            }
        },
    },
};
</script>
