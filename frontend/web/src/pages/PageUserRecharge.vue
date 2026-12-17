<!-- page-user-recharge：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="user-page">
        <div class="panel recharge-panel">
            <h3 class="panel-title">余额充值</h3>
            <div class="chips">
                <a
                    v-for="q in quick"
                    :key="q"
                    class="chip"
                    :class="{ active: Number(amount) === q }"
                    @click.prevent="amount = q"
                    >¥{{ q }}</a
                >
            </div>
            <div class="field">
                <label class="field-label">充值金额（元）</label
                ><input class="input" v-model.trim="amount" type="number" min="1" placeholder="单笔限额见下方提示" />
            </div>
            <div class="field">
                <label class="field-label">支付方式</label>
                <div class="pay-list">
                    <label
                        v-for="p in store.rechargePays"
                        :key="p.id"
                        class="pay-item"
                        :class="{ active: payId === p.id }"
                        ><input type="radio" :value="p.id" v-model="payId" /><span>{{ p.name }}</span></label
                    >
                </div>
            </div>
            <button class="btn btn-primary btn-block" :disabled="submitting || !amount || !payId" @click="submit">
                {{ submitting ? '创建中...' : '去支付' }}
            </button>
            <div class="muted sm recharge-note">充值成功后余额实时到账，可在余额流水中查看记录。</div>
        </div>
    </div>
</template>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';

/**
 * 组件 page-user-recharge
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-user-recharge',
    data: function () {
        return { amount: '', payId: 0, submitting: false, quick: [10, 30, 50, 100, 200, 500] };
    },
    created: function () {
        if (this.store.rechargePays.length) {
            this.payId = this.store.rechargePays[0].id;
        }
    },
    methods: {
        submit: async function () {
            if (this.submitting) {
                return;
            }
            this.submitting = true;
            try {
                var res = await ShopAPI.post('user/recharge', { amount: Number(this.amount), pay_id: this.payId });
                ShopUtil.toast('充值单已创建，正在跳转支付...', 'success');
                location.href = res.pay.url;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.submitting = false;
        },
    },
};
</script>
