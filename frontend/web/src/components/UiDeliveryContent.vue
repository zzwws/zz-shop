<template>
    <div v-if="file" class="order-row delivery-file">
        <div>
            <span>{{ file.name }}</span>
            <span v-if="file.size" class="muted sm">（{{ fileSize }}）</span>
        </div>
        <button class="btn btn-sm" type="button" :disabled="downloading" @click="downloadFile">
            {{ downloading ? '下载中…' : '下载文件' }}
        </button>
    </div>
    <p v-else-if="delivery.type === 'file'" class="muted sm" role="status">文件暂不可用，请联系商家。</p>
    <template v-else-if="delivery.secret">
        <pre class="secret-text">{{ delivery.secret }}</pre>
        <div class="btn-row delivery-actions">
            <button class="btn btn-sm" type="button" @click="copyText">{{ isManual ? '复制内容' : '复制卡密' }}</button>
            <button class="btn btn-sm" type="button" @click="downloadText">{{ isManual ? '下载文本' : '下载文本卡密' }}</button>
        </div>
    </template>
</template>

<script>
import { api as ShopAPI } from '@/core/api.js';
import { util as ShopUtil } from '@/core/store.js';

/** 订单详情和卡密库使用同一套交付操作，临时链接仅用于保存已获授权的内容。 */
function saveDelivery(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export default {
    name: 'ui-delivery-content',
    props: {
        delivery: { type: Object, required: true },
        file: { type: Object, default: null },
    },
    /** 按文件单独记录下载状态，避免连续点击重复获取大文件。 */
    data() {
        return { downloading: false };
    },
    computed: {
        /** 商家填写的内容不一定是卡密，保留原文和换行。 */
        isManual() {
            return this.delivery.type === 'manual';
        },
        /** 大小来自交付记录，不提前向私有存储请求文件。 */
        fileSize() {
            const bytes = this.file.size;
            if (bytes < 1024) return `${bytes} B`;
            if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`;
            return `${(bytes / 1048576).toFixed(1)} MB`;
        },
    },
    methods: {
        /** 下载按单号和已售卡号重新鉴权，游客查单凭证只放 POST 请求体。 */
        async downloadFile() {
            if (this.downloading) return;
            this.downloading = true;
            const { file, delivery } = this;
            try {
                const blob = await ShopAPI.download('order/file', {
                    // 会员详情用订单号；游客查单复用当时通过校验的输入（订单号或联系方式）
                    identify: delivery.__identify || delivery.trade_no,
                    // 联系方式可能对应多笔订单，补上本交付所属订单号定位到具体这一笔
                    trade_no: delivery.trade_no,
                    card_id: file.id,
                    password: delivery.__password || '',
                });
                // 网关异常页可能以 200 返回 HTML，不能把它当成用户的交付文件保存。
                if (!blob.size || blob.type.split(';')[0].trim() !== 'application/octet-stream') {
                    throw new Error('文件暂不可用，请稍后重试');
                }
                saveDelivery(blob, file.name);
            } catch (error) {
                ShopUtil.toast(error.message || '文件下载失败', 'error');
            } finally {
                this.downloading = false;
            }
        },
        /** 卡密库按单张下载时附上卡号，同单多张文本卡不会使用同一文件名。 */
        downloadText() {
            const tradeNo = String(this.delivery.trade_no).replace(/[^a-zA-Z0-9_-]/g, '');
            const suffix = this.delivery.type === 'text' ? `_${this.delivery.id}` : '';
            const blob = new Blob([this.delivery.secret], { type: 'text/plain;charset=utf-8' });
            saveDelivery(blob, `${this.isManual ? '发货内容' : '卡密'}_${tradeNo}${suffix}.txt`);
        },
        /** 复用商城的剪贴板兼容处理，失败时仍可手动选择明文。 */
        async copyText() {
            const ok = await ShopUtil.copyText(this.delivery.secret).catch(() => false);
            ShopUtil.toast(ok ? (this.isManual ? '内容已复制' : '卡密已复制') : '复制失败，请手动选择复制', ok ? 'success' : 'error');
        },
    },
};
</script>

<style scoped>
.delivery-file { gap: 8px; align-items: center; flex-wrap: wrap; }
.delivery-file > div { min-width: 0; overflow-wrap: anywhere; }
.delivery-file .btn { flex: none; }
.delivery-actions { flex-wrap: wrap; }
</style>
