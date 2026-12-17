<!-- page-user-ticket-detail：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <ui-loading v-if="loading"></ui-loading
        ><template v-else-if="ticket"
            ><div class="panel">
                <div class="panel-head">
                    <h3 class="panel-title">{{ ticket.title }}</h3>
                    <button v-if="ticket.status !== 3" class="btn btn-sm" @click="close">关闭工单</button>
                </div>
                <div class="muted sm">工单号：{{ ticket.ticket_no }} · 提交于 {{ util.time(ticket.create_time) }}</div>
            </div>
            <div class="msg-list">
                <div
                    v-for="m in messages"
                    :key="m.id"
                    class="msg-item"
                    :class="Number(m.sender) === 1 ? 'msg-admin' : 'msg-user'"
                >
                    <div class="msg-meta">{{ Number(m.sender) === 1 ? '客服' : '我' }} · {{ util.time(m.create_time) }}</div>
                    <UiRichText class="msg-bubble" :html="Number(m.sender) === 1 ? m.content_html : ''" :text="m.content" />
                </div>
            </div>
            <div v-if="ticket.status !== 3 && ticket.status !== 2" class="panel reply-panel">
                <textarea class="input textarea" v-model.trim="content" rows="4" placeholder="输入回复内容"></textarea>
                <div class="btn-row">
                    <button class="btn btn-primary" :disabled="sending || !content" @click="reply">
                        {{ sending ? '发送中...' : '发送回复' }}
                    </button>
                </div>
            </div>
            <div v-else class="panel muted">工单已结束，如仍有问题请新建工单。</div></template
        >
    </div>
</template>

<script>
import UiRichText from '@/components/UiRichText.vue';
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-ticket-detail
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-ticket-detail',
    components: { UiRichText },
    data: function () {
        return { ticket: null, messages: [], content: '', loading: true, sending: false };
    },
    created: function () {
        this.load();
    },
    methods: {
        load: async function () {
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/ticketDetail', { id: this.$route.params.id });
                this.ticket = res.ticket;
                this.messages = res.messages;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        reply: async function () {
            if (this.sending || !this.content) {
                return;
            }
            this.sending = true;
            try {
                await ShopAPI.post('user/ticketReply', { id: this.ticket.id, content: this.content });
                this.content = '';
                this.load();
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.sending = false;
        },
        close: async function () {
            try {
                await ShopAPI.post('user/ticketClose', { id: this.ticket.id });
                ShopUtil.toast('工单已关闭', 'success');
                this.load();
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
        },
    },
};
</script>
