<!-- page-user-tickets：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel">
            <div class="panel-head">
                <h3 class="panel-title">我的工单</h3>
                <button class="btn btn-primary btn-sm" @click="toggleCreate">
                    {{ creating ? '收起' : '新建工单' }}
                </button>
            </div>
            <form v-if="creating" class="auth-form" @submit.prevent="submit">
                <div class="field">
                    <label class="field-label">类型</label>
                    <div class="chips">
                        <a class="chip" :class="{ active: form.type === 0 }" @click.prevent="form.type = 0">售前咨询</a
                        ><a class="chip" :class="{ active: form.type === 1 }" @click.prevent="form.type = 1"
                            >售后支持</a
                        >
                    </div>
                </div>
                <div class="field">
                    <label class="field-label">优先级</label>
                    <div class="chips">
                        <a class="chip" :class="{ active: form.priority === 0 }" @click.prevent="form.priority = 0"
                            >低</a
                        ><a class="chip" :class="{ active: form.priority === 1 }" @click.prevent="form.priority = 1"
                            >中</a
                        ><a class="chip" :class="{ active: form.priority === 2 }" @click.prevent="form.priority = 2"
                            >高</a
                        >
                    </div>
                </div>
                <div class="field">
                    <label class="field-label">关联订单号 <span class="muted">选填</span></label
                    ><input class="input" v-model.trim="form.order_trade_no" placeholder="如与订单相关请填写订单号" />
                </div>
                <div class="field">
                    <label class="field-label">标题</label
                    ><input class="input" v-model.trim="form.title" placeholder="一句话描述问题" />
                </div>
                <div class="field">
                    <label class="field-label">内容</label
                    ><textarea
                        class="input textarea"
                        v-model.trim="form.content"
                        rows="5"
                        placeholder="详细描述您遇到的问题"
                    ></textarea>
                </div>
                <button class="btn btn-primary" type="submit">提交工单</button>
            </form>
            <ui-loading v-if="loading"></ui-loading><ui-empty v-else-if="!list.length" text="暂无工单"></ui-empty>
            <div v-else class="ticket-list">
                <router-link v-for="t in list" :key="t.id" :to="'/user/tickets/' + t.id" class="ticket-item"
                    ><div class="ticket-item-head">
                        <span class="ticket-title">{{ t.title }}</span
                        ><span class="badge" :class="'badge-' + stCls(t.status)">{{ stText(t.status) }}</span>
                    </div>
                    <div class="muted sm">{{ t.ticket_no }} · {{ util.time(t.last_time) }} · {{ t.last_content }}</div>
                    <span v-if="t.user_unread > 0" class="badge badge-danger"
                        >{{ t.user_unread }}条新回复</span
                    ></router-link
                >
            </div>
            <ui-pagination :page="page" :limit="limit" :count="count" @change="load"></ui-pagination>
        </div>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-tickets
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-tickets',
    data: function () {
        return {
            list: [],
            count: 0,
            page: 1,
            limit: 10,
            loading: true,
            creating: false,
            form: { title: '', content: '', type: 0, priority: 1, order_trade_no: '' },
        };
    },
    created: function () {
        this.load(1);
    },
    methods: {
        load: async function (page) {
            this.page = page || 1;
            this.loading = true;
            try {
                var res = await ShopAPI.get('user/tickets', { page: this.page, limit: this.limit });
                this.list = res.list;
                this.count = res.count;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        toggleCreate: function () {
            this.creating = !this.creating;
        },
        submit: async function () {
            try {
                await ShopAPI.post('user/ticketCreate', this.form);
                ShopUtil.toast('工单已提交', 'success');
                this.creating = false;
                this.form = { title: '', content: '', type: 0, priority: 1, order_trade_no: '' };
                this.load(1);
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
        },
        stText: function (s) {
            return ['待客服处理', '等待您回复', '已解决', '已关闭'][s] || '未知';
        },
        stCls: function (s) {
            return ['warn', 'info', 'success', 'muted'][s] || 'muted';
        },
    },
};
</script>
