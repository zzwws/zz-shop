<!-- page-item：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <section class="container page-item">
        <ui-loading v-if="loading"></ui-loading
        ><template v-else-if="goods"
            ><nav class="item-breadcrumb" aria-label="当前位置"><router-link to="/">首页</router-link><span aria-hidden="true">/</span><span>商品详情</span></nav>
            <div class="item-layout">
                <div class="item-cover panel">
                    <img v-if="goods.cover" :src="goods.cover" alt="" />
                    <div v-else class="goods-cover-empty big"><voucher-icon /></div>
                </div>
                <div class="item-main">
                    <div class="item-head">
                        <span class="item-eyebrow">商品详情</span>
                        <h2 class="item-title">{{ goods.name }}</h2>
                        <div class="item-badges">
                            <span v-if="goods.seckill" class="badge badge-danger">限时秒杀</span
                            ><span class="badge" :class="goods.delivery_way === 0 ? 'badge-success' : 'badge-info'">{{
                                goods.delivery_way === 0 ? '自动发货' : '人工发货'
                            }}</span
                            ><span v-if="goods.recommend" class="badge badge-primary">推荐</span
                            ><span
                                v-for="(t, i) in goods.tags"
                                :key="i"
                                class="tag"
                                :style="{ background: (t.color || '#8b909e') + '1a', color: t.color || '#8b909e' }"
                                >{{ t.text }}</span
                            >
                        </div>
                    </div>
                    <div v-if="displayUnitPrice != null" class="price big-price">
                        <i>¥</i><b>{{ util.money(displayUnitPrice) }}</b>
                        <s v-if="originPrice > Number(displayUnitPrice)">¥{{ util.money(originPrice) }}</s>
                    </div>
                    <div class="item-meta">
                        <span v-if="!goods.stock_hidden">库存：{{ goods.stock < 0 ? '充足' : goods.stock }}</span
                        ><span>已售：{{ goods.sales }}</span>
                    </div>
                    <div v-if="wholesaleTiers.length" class="wholesale-box">
                        <span class="muted">批发优惠：</span
                        ><a
                            v-for="quantity in wholesaleTiers"
                            :key="quantity"
                            class="tag tag-click"
                            @click.prevent="setQuantity(quantity)"
                            >满{{ quantity }}件可享批发价</a
                        >
                    </div>
                    <div class="form-box">
                        <div v-if="hasSkus" class="field">
                            <label class="field-label">商品规格</label>
                            <div class="chips sku-chips">
                                <button
                                    v-for="s in goods.skus"
                                    :key="s.id"
                                    type="button"
                                    class="chip"
                                    :class="{ active: skuId === s.id }"
                                    :disabled="!goods.stock_hidden && s.stock < goods.minimum"
                                    @click="selectSku(s.id)"
                                >
                                    {{ s.name }}
                                </button>
                            </div>
                            <p v-if="!goods.skus.length" class="muted sm">暂无启用规格，暂不可购买</p>
                            <p v-else-if="currentSku && !goods.stock_hidden" class="muted sm">
                                所选规格库存：{{ currentSku.stock }}
                            </p>
                        </div>
                        <div v-if="draftEnabled" class="field">
                            <label class="field-label">选择卡密</label>
                            <select class="input" v-model.number="draftId" @change="onDraftChange">
                                <option :value="0">随机发货（不预选）</option>
                                <option v-for="card in availableDrafts" :key="card.id" :value="card.id">
                                    #{{ card.id }}{{ card.type === 'file' ? ' · 文件卡' : '' }}{{ card.note ? ' · ' + card.note : '' }}
                                </option>
                            </select>
                            <p class="muted sm">
                                预选指定卡密{{ goods.draft_premium > 0 ? `，加价 ¥${goods.draft_premium}/件` : '' }}；仅支持单件购买，付款后可见卡密内容
                            </p>
                        </div>
                        <div class="field">
                            <label class="field-label">购买数量</label>
                            <div class="stepper">
                                <button class="stepper-btn" :disabled="Boolean(draftId)" @click="changeNum(-1)"
                                    >-</button
                                ><input class="stepper-input" v-model.number="num" type="number" readonly /><button
                                    class="stepper-btn"
                                    :disabled="Boolean(draftId)"
                                    @click="changeNum(1)"
                                >
                                    +
                                </button>
                            </div>
                        </div>
                        <div v-for="field in goods.purchase_fields || []" :key="field.id" class="field">
                            <label class="field-label" :for="'purchase-' + field.id">{{ field.label }} <span v-if="field.required">*</span></label>
                            <select v-if="field.type === 'select'" :id="'purchase-' + field.id" v-model="purchaseData[field.id]" class="input" :required="Boolean(field.required)" :disabled="submitting">
                                <option value="">{{ field.placeholder || ('请选择' + field.label) }}</option>
                                <option v-for="option in field.options || []" :key="option" :value="option">{{ option }}</option>
                            </select>
                            <textarea v-else-if="field.type === 'textarea'" :id="'purchase-' + field.id" v-model="purchaseData[field.id]" class="input textarea" rows="3" :placeholder="field.placeholder || ''" maxlength="500" :required="Boolean(field.required)" autocomplete="off" :disabled="submitting"></textarea>
                            <input v-else :id="'purchase-' + field.id" v-model="purchaseData[field.id]" class="input" :type="field.type === 'number' ? 'number' : 'text'" :inputmode="field.type === 'number' ? 'numeric' : null" :placeholder="field.placeholder || ''" :maxlength="field.type === 'number' ? 12 : 500" :min="field.type === 'number' ? 0 : null" step="1" :required="Boolean(field.required)" autocomplete="off" :disabled="submitting" />
                        </div>
                        <div class="field">
                            <label class="field-label">联系方式</label
                            ><input class="input" v-model.trim="contact" :placeholder="contactPlaceholder" />
                        </div>
                        <div v-if="goods.password_status === 1" class="field">
                            <label class="field-label">查询密码</label
                            ><input
                                class="input"
                                v-model.trim="queryPassword"
                                type="password"
                                placeholder="6-20位，用于查询订单与卡密"
                            />
                        </div>
                        <div v-if="goods.coupon" class="field">
                            <label class="field-label">优惠券</label
                            ><input
                                class="input"
                                v-model.trim="couponCode"
                                placeholder="有优惠码请输入，仅限单件订单"
                            />
                        </div>
                    </div>
                    <div class="pay-box">
                        <div class="field-label">支付方式</div>
                        <p v-if="!availablePays.length" class="muted sm">
                            暂无可用支付方式。<router-link v-if="!store.user" :to="loginTarget"
                                >登录后可使用余额支付</router-link
                            >
                        </p>
                        <div v-else class="pay-list">
                            <label
                                v-for="p in availablePays"
                                :key="p.id"
                                class="pay-item"
                                :class="{ active: payId === p.id }"
                                ><input type="radio" :value="p.id" v-model="payId" /><img
                                    v-if="p.icon_url"
                                    class="pay-icon-img"
                                    :src="p.icon_url"
                                    :alt="p.name"
                                /><span>{{ p.name }}</span></label
                            >
                        </div>
                    </div>
                    <div v-if="!needLogin && !soldOut && payId" role="status" aria-live="polite" class="total-line">
                        <template v-if="quote">
                            <div>商品小计：¥{{ quote.subtotal }}</div>
                            <div v-if="Number(quote.coupon_money) > 0">优惠券：−¥{{ quote.coupon_money }}</div>
                            <div>支付手续费：¥{{ quote.pay_cost }}</div>
                            <div>
                                预计应付：<strong class="price">¥{{ quote.pay_amount }}</strong>
                            </div>
                        </template>
                        <span v-else-if="quoteLoading">正在获取报价…</span>
                        <template v-else-if="quoteError">
                            <span>{{ quoteError }}</span>
                            <button type="button" class="btn btn-sm" @click="refreshQuote()">重新报价</button>
                        </template>
                    </div>
                    <div v-if="needsCaptcha" class="field order-captcha">
                        <label class="field-label" for="order-captcha-code">下单图形验证码</label>
                        <div class="input-group captcha-controls">
                            <input
                                id="order-captcha-code"
                                class="input"
                                v-model.trim="captchaCode"
                                maxlength="5"
                                autocomplete="off"
                                autocapitalize="off"
                                spellcheck="false"
                                placeholder="请输入图片中的字符"
                                :disabled="!captchaToken || submitting"
                            />
                            <button
                                type="button"
                                class="btn captcha-refresh"
                                :disabled="captchaLoading || submitting"
                                @click="refreshCaptcha()"
                            >
                                <img
                                    v-if="captchaImage"
                                    :src="captchaImage"
                                    width="176"
                                    height="54"
                                    alt="点击刷新图形验证码"
                                />
                                <span v-else>{{ captchaLoading ? '加载中…' : '获取验证码' }}</span>
                            </button>
                        </div>
                        <div v-if="captchaError" class="muted sm" role="status">{{ captchaError }}</div>
                    </div>
                    <div v-if="store.user && store.site.promote_enable" class="item-share">
                        <button class="btn btn-sm" type="button" @click="copyPromotionLink">复制商品推广链接</button>
                        <span class="muted sm">好友通过链接注册并绑定后购买，才按规则返佣；已有会员和游客购买不因点击链接改变归属。</span>
                    </div>
                    <div class="item-actions">
                        <button
                            class="btn btn-primary btn-buy"
                            :disabled="
                                submitting ||
                                soldOut ||
                                (!needLogin &&
                                    (!quote || (needsCaptcha && (!captchaToken || captchaCode.length !== 5))))
                            "
                            @click="submit"
                        >
                            {{ soldOut ? '已售罄' : submitting ? '提交中...' : needLogin ? '登录后购买' : '立即购买' }}
                        </button>
                    </div>
                    <div v-if="goods.delivery_message" class="panel tip-panel">{{ goods.delivery_message }}</div>
                </div>
            </div>
            <div v-if="goods.description" class="panel desc-panel">
                <h3 class="panel-title">商品说明</h3>
                <UiRichText class="rich" :html="goods.description" />
            </div>
        </template>
    </section>
</template>

<style scoped>
.order-captcha {
    margin-top: 14px;
}
.captcha-controls {
    align-items: center;
    flex-wrap: wrap;
}
.captcha-controls .input {
    flex: 1 1 150px;
}
.captcha-refresh {
    padding: 0;
    overflow: hidden;
    min-height: 40px;
}
.captcha-refresh span {
    padding: 0 14px;
}
.captcha-refresh img {
    display: block;
    object-fit: contain;
}
.item-share { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 12px 0; }
.item-share .muted { flex: 1 1 240px; }
</style>

<script>
import { util as ShopUtil } from '@/core/store.js';
import { api as ShopAPI } from '@/core/api.js';
import UiRichText from '@/components/UiRichText.vue';
import VoucherIcon from '@/components/VoucherIcon.vue';

/**
 * 组件 page-item
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'page-item',
    components: { UiRichText, VoucherIcon },
    data: function () {
        return {
            goods: null,
            loading: true,
            submitting: false,
            num: 1,
            contact: '',
            queryPassword: '',
            purchaseData: {},
            couponCode: '',
            payId: 0,
            skuId: 0,
            draftId: 0,
            requestNo: '',
            quote: null,
            quoteLoading: false,
            quoteError: '',
            quoteTimer: null,
            quoteRequestId: 0,
            captchaRequired: false,
            captchaCode: '',
            captchaToken: '',
            captchaImage: '',
            captchaLoading: false,
            captchaError: '',
        };
    },
    computed: {
        contactPlaceholder: function () {
            var map = { 0: '手机号 / 邮箱 / QQ号', 1: '请输入手机号', 2: '请输入邮箱', 3: '请输入QQ号' };
            return map[this.goods ? this.goods.contact_type : 0] || '联系方式';
        },
        /** 已有规格记录即为规格模式，全停用时也不回退到原商品购买。 */
        hasSkus() {
            return Boolean(this.goods?.sku_mode);
        },
        /** 在启用规格中查找当前选项。 */
        currentSku() {
            return this.goods?.skus?.find((sku) => sku.id === this.skuId) || null;
        },
        /** 当前预选的卡。 */
        currentDraft() {
            return this.goods?.drafts?.find((card) => card.id === this.draftId) || null;
        },
        /** 报价返回前用所选规格的单件价，不显示其他规格的起售价。 */
        baseUnitPrice() {
            return this.hasSkus ? this.currentSku?.price : this.goods?.price;
        },
        /** 成功报价后展示实际单价（含数量档位）。 */
        displayUnitPrice() {
            return this.quote?.unit_price ?? this.baseUnitPrice;
        },
        /** 划线价与当前可购买选项使用同一口径。 */
        originPrice() {
            return this.hasSkus ? this.currentSku?.origin_price : this.goods?.origin_price;
        },
        /** 预选列表只显示当前规格的卡，不允许跨规格选取。 */
        availableDrafts() {
            return (this.goods?.drafts || []).filter((card) => card.sku_id === (this.hasSkus ? this.skuId : 0));
        },
        /** 预选入口：商品开放且当前规格有可选卡。 */
        draftEnabled() {
            return Boolean(this.goods?.draft_status && this.availableDrafts.length && this.goods.minimum === 1);
        },
        /** 只有影响计价的输入变化才触发报价，联系方式和查询密码不发送。 */
        quoteInput() {
            if (!this.goods || this.soldOut || this.needLogin || !this.payId) return null;
            return {
                commodity_id: this.goods.id,
                sku_id: this.hasSkus ? this.skuId : 0,
                card_id: this.draftEnabled ? this.draftId : 0,
                num: this.num,
                pay_id: this.payId,
                coupon_code: this.couponCode,
            };
        },
        /** 规格商品按所选规格的库存判断售罄；隐藏库存时交给后端校验。 */
        soldOut() {
            if (!this.goods) return false;
            if (this.hasSkus && !this.currentSku) return true;
            if (this.goods.stock_hidden) return false;
            return this.maxQuantity < this.goods.minimum;
        },
        /** 只有可进入购买流程的买家才需要加载验证码。 */
        needsCaptcha() {
            return this.captchaRequired && Boolean(this.goods && this.payId && !this.needLogin && !this.soldOut);
        },
        /** 余额支付需要会员；零价单可沿用零手续费通道，后端仍按原规则核价和发货。 */
        availablePays() {
            return this.store.pays.filter(
                (pay) =>
                    this.store.user ||
                    Number(pay.type) !== 0 ||
                    (this.baseUnitPrice === 0 && (Number(pay.cost) === 0 || Number(pay.cost_type) === 1)),
            );
        },
        /** 登录后返回当前商品，避免买家重新查找。 */
        loginTarget() {
            return { path: '/login', query: { redirect: this.$route.fullPath } };
        },
        needLogin: function () {
            return !this.store.user && (!this.store.site.guest_buy || (this.goods && this.goods.only_user));
        },
        /** 只显示可通过数量选择器使用的批发档。 */
        wholesaleTiers() {
            if (this.goods?.seckill || (this.hasSkus && (!this.currentSku || this.currentSku.fixed_price))) return [];
            return (this.goods?.wholesale_quantities || []).filter(
                (num) => num >= this.goods.minimum && num <= this.maxQuantity,
            );
        },
        /** 隐藏库存时仍交给后端校验，不用步进器提示具体库存。规格商品按所选规格库存限数；预选固定单件。 */
        maxQuantity() {
            if (this.draftEnabled && this.draftId) return 1;
            const max = Math.min(this.goods?.maximum || 9999, 9999);
            const stock = this.hasSkus && this.currentSku ? this.currentSku.stock : this.goods?.stock;
            return !this.goods?.stock_hidden && stock >= 0 ? Math.min(max, stock) : max;
        },
    },
    watch: {
        /** 进入可购买状态时自动加载独立的验证码。 */
        needsCaptcha(required) {
            if (required && !this.captchaToken && !this.captchaLoading) this.refreshCaptcha();
        },
        /** 数量、优惠码或渠道变化时撤销旧报价，并合并短时间内的连续输入。 */
        quoteInput() {
            this.refreshQuote(250);
        },
        /** 切换登录态或加载商品后，默认选择首个可用渠道；保留仍然有效的手选渠道。 */
        availablePays: {
            immediate: true,
            handler(pays) {
                if (!pays.some((pay) => pay.id === this.payId)) {
                    this.payId = pays[0]?.id || 0;
                }
            },
        },
    },
    /** 进入商品页即生成本次提交的幂等号并读取商品信息。 */
    created: function () {
        this.captchaRequired = Boolean(this.store.site.order_captcha);
        // 幂等号：同一次浏览会话内重复点击提交都对应同一订单，防双击重复扣款
        this.requestNo = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
        this.load();
    },
    /** 离开商品页后不再处理未完成的报价。 */
    beforeUnmount() {
        clearTimeout(this.quoteTimer);
        this.quoteRequestId++;
    },
    methods: {
        /** 商品分享沿用注册邀请码绑定机制，不改动游客和已有会员订单的归属。 */
        async copyPromotionLink() {
            const code = this.store.user?.invite_code || '';
            if (!/^[A-Za-z0-9]{1,32}$/.test(code)) {
                ShopUtil.toast('邀请码不可用，请重新登录后重试', 'error');
                return;
            }
            const link = new URL(window.location.href);
            link.search = '';
            link.hash = `/item/${this.goods.id}?invite=${encodeURIComponent(code)}`;
            const ok = await ShopUtil.copyText(link.toString()).catch(() => false);
            ShopUtil.toast(ok ? '商品推广链接已复制' : '复制失败，请重试', ok ? 'success' : 'error');
        },
        /** 更换图片时同步清空旧答案，失败后保留手动重试入口。 */
        async refreshCaptcha() {
            if (this.captchaLoading) return;
            this.captchaCode = '';
            this.captchaToken = '';
            this.captchaImage = '';
            this.captchaError = '';
            this.captchaLoading = true;
            try {
                const challenge = await ShopAPI.post('order/captcha');
                this.captchaToken = challenge.token;
                this.captchaImage = challenge.image;
            } catch (error) {
                if (error.code === 410) {
                    this.captchaRequired = false;
                } else {
                    this.captchaError = error.message || '验证码加载失败，请重试';
                }
            } finally {
                this.captchaLoading = false;
            }
        },
        /** 清空失效报价，延迟发起新请求，且只接受最新一次响应。 */
        refreshQuote(delay = 0) {
            clearTimeout(this.quoteTimer);
            const requestId = ++this.quoteRequestId;
            const input = this.quoteInput;
            this.quote = null;
            this.quoteError = '';
            this.quoteLoading = Boolean(input);
            if (input) {
                this.quoteTimer = setTimeout(() => this.fetchQuote(input, requestId), delay);
            }
        },
        /** 只读获取报价，失败时保留可重试提示。 */
        async fetchQuote(input, requestId) {
            try {
                const result = await ShopAPI.post('order/quote', input);
                if (requestId === this.quoteRequestId) this.quote = result;
            } catch (error) {
                if (requestId === this.quoteRequestId) this.quoteError = error.message || '报价失败，请重试';
            } finally {
                if (requestId === this.quoteRequestId) this.quoteLoading = false;
            }
        },
        /** 读取商品详情并设置最小购买数量与默认规格。 */
        load: async function () {
            this.loading = true;
            try {
                var res = await ShopAPI.get('shop/detail', { id: this.$route.params.id });
                this.goods = res;
                this.num = this.goods.minimum || 1;
                // 购买字段按类型回填默认值：下拉默认空（显示占位项），其余保持空文本
                const defaults = {};
                for (const field of this.goods.purchase_fields || []) defaults[field.id] = '';
                this.purchaseData = defaults;
                // 默认选中首个可售规格；全部售罄时也选首个，按钮走售罄态给出明确文案
                const skus = this.goods.skus || [];
                const first = skus.find((sku) => this.goods.stock_hidden || sku.stock >= this.goods.minimum) || skus[0];
                this.skuId = first?.id || 0;
            } catch (e) {
                if (e.apiError) {
                    ShopUtil.toast(e.message, 'error');
                }
            }
            this.loading = false;
        },
        /** 切换到库存较少的规格时收紧数量，避免提交上个规格的数量。 */
        selectSku(id) {
            if (this.submitting || id === this.skuId) return;
            // 切换规格前清理上个卡池的预选，避免没有可选卡时残留单件限制。
            if (this.draftId && this.currentDraft?.sku_id !== id) this.draftId = 0;
            this.skuId = id;
            this.num = Math.max(this.goods.minimum, Math.min(this.num, this.maxQuantity));
        },
        /** 预选一张卡：自动带出其所属规格并锁定单件。 */
        onDraftChange() {
            if (this.submitting) return;
            this.currentDraft && (this.skuId = this.currentDraft.sku_id);
            this.num = 1;
        },
        /** 步进和批发档快捷入口使用相同的数量限制。 */
        changeNum(delta) {
            this.setQuantity(this.num + delta);
        },
        /** 仅更新为可选数量，由监听器刷新报价。 */
        setQuantity(quantity) {
            if (quantity >= this.goods.minimum && quantity <= this.maxQuantity) {
                this.num = quantity;
            }
        },
        /** 携带已展示的报价做一致性校验，不用它作为成交金额。 */
        submit: async function () {
            if (this.needLogin) {
                ShopUtil.toast('该商品需要登录后购买', 'info');
                this.$router.push({ path: '/login', query: { redirect: this.$route.fullPath } });
                return;
            }
            if (
                this.submitting ||
                !this.quote ||
                (this.needsCaptcha && (!this.captchaToken || this.captchaCode.length !== 5))
            ) {
                return;
            }
            for (const field of this.goods.purchase_fields || []) {
                const value = String(this.purchaseData[field.id] || '').trim();
                if (field.required && !value) {
                    ShopUtil.toast((field.type === 'select' ? '请选择' : '请填写') + field.label, 'error');
                    document.getElementById('purchase-' + field.id)?.focus();
                    return;
                }
                if (value && field.type === 'number' && !/^\d{1,12}$/.test(value)) {
                    ShopUtil.toast('请填写正确的数字：' + field.label, 'error');
                    document.getElementById('purchase-' + field.id)?.focus();
                    return;
                }
            }
            const quotedPayAmount = this.quote.pay_amount;
            this.submitting = true;
            try {
                var res = await ShopAPI.post('order/create', {
                    commodity_id: this.goods.id,
                    sku_id: this.hasSkus ? this.skuId : 0,
                    card_id: this.draftEnabled ? this.draftId : 0,
                    num: this.num,
                    contact: this.contact,
                    password: this.queryPassword,
                    coupon_code: this.couponCode,
                    pay_id: this.payId,
                    request_no: this.requestNo,
                    quoted_pay_amount: quotedPayAmount,
                    // 数字输入框的 v-model 会给出数值，服务端快照只接收文本，这里统一转字符串
                    purchase_data: Object.fromEntries((this.goods.purchase_fields || []).map((field) => [field.id, String(this.purchaseData[field.id] ?? '')])),
                    purchase_version: this.goods.purchase_version,
                    ...(this.needsCaptcha ? { captcha_token: this.captchaToken, captcha: this.captchaCode } : {}),
                });
                // 记住游客订单（订单号+查询密码），重复查看无需重输
                if (!this.store.user) {
                    // 自设查询密码的订单保存密码，其余订单凭订单号即可回看
                    ShopUtil.rememberGuestOrder(res.order.trade_no, res.query_password || '');
                }
                if (res.pay.type === 'url') {
                    location.href = res.pay.url;
                    return;
                }
                ShopUtil.toast(res.pay.type === 'free' ? '购买成功' : '支付成功', 'success');
                this.$router.push({ path: '/order/result', query: { order_no: res.order.trade_no } });
            } catch (e) {
                if (e.apiError) ShopUtil.toast(e.message, 'error');
                if (e.code === 409) this.refreshQuote();
                if (e.code === 428) this.captchaRequired = true;
                // 校验已消费验证码，即便后续下单校验失败也必须使用新图片。
                if (this.needsCaptcha) this.refreshCaptcha();
            } finally {
                this.submitting = false;
            }
        },
    },
};
</script>
