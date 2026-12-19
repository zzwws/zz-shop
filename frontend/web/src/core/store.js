/**
 * 全局状态与工具：站点信息/当前用户/分类/支付方式/toast/游客订单记忆
 * store/util 在应用创建时同时挂到window（ShopStore/ShopUtil），兼容组件内直接引用
 */
import { reactive } from 'vue';

/** 跨标签会话通知键：仅保存变化标记，不保存会员资料或凭据。 */
const SESSION_EPOCH_KEY = 'zz_shop_session_epoch';

export const store = reactive({
    ready: false,
    site: {},
    themeSettings: {},
    categories: [],
    pays: [],
    rechargePays: [],
    user: null,
    userMeta: null,
    userLevelName: '',
    toasts: [],
    toastSeq: 0,
    /** 未登录访问受保护页面时回调（由 createApp 注册路由跳转） */
    onUnauthorized: null,
    /** 其他标签页登录广播后的同步回调（由 createApp 注册） */
    onSessionEpochChanged: null,
});

/**
 * 写入不含凭据的会话变更标记，供其他标签接收 storage 事件。
 * 随机后缀避免同一毫秒的两个通知被浏览器合并。
 */
export function publishSessionEpoch() {
    try {
        localStorage.setItem(SESSION_EPOCH_KEY, Date.now() + '-' + Math.random().toString(36).slice(2));
    } catch (e) {
        /* 隐私模式忽略 */
    }
}

/**
 * 监听其他标签页的登录广播（应用入口调用一次并注册 onSessionEpochChanged）
 */
export function watchSessionEpoch() {
    window.addEventListener('storage', (e) => {
        if (e.key === SESSION_EPOCH_KEY && e.newValue && store.onSessionEpochChanged) {
            store.onSessionEpochChanged();
        }
    });
}

/**
 * 全局toast提示
 * @param {string} msg 文案
 * @param {string} type success/error/info
 */
export function toast(msg, type) {
    const id = ++store.toastSeq;
    store.toasts.push({ id, msg, type: type || 'info' });
    setTimeout(() => {
        const idx = store.toasts.findIndex((t) => t.id === id);
        if (idx > -1) {
            store.toasts.splice(idx, 1);
        }
    }, 2600);
}

/**
 * 金额格式化：2位小数字符串
 * @param {number|string} val
 * @returns {string}
 */
export function money(val) {
    return Number(val || 0).toFixed(2);
}

/**
 * 时间显示格式化：兼容模型自动时间戳（'Y-m-d H:i:s' 字符串）与普通秒级整数
 * @param {number|string} ts
 * @returns {string}
 */
export function time(ts) {
    if (typeof ts === 'string' && ts.indexOf('-') > -1) {
        return ts;
    }
    ts = Number(ts || 0);
    if (!ts) {
        return '-';
    }
    const d = new Date(ts * 1000);
    const p = (n) => (n < 10 ? '0' : '') + n;
    return (
        d.getFullYear() +
        '-' +
        p(d.getMonth() + 1) +
        '-' +
        p(d.getDate()) +
        ' ' +
        p(d.getHours()) +
        ':' +
        p(d.getMinutes())
    );
}

/**
 * 订单状态文案与样式
 * @param {number} status 0待支付 1已支付 2已发货 3已关闭 4退款处理中 5已退款
 * @returns {{text: string, cls: string}}
 */
export function orderStatus(status) {
    const map = {
        0: { text: '待支付', cls: 'warn' },
        1: { text: '已支付待发货', cls: 'info' },
        2: { text: '已完成', cls: 'success' },
        3: { text: '已关闭', cls: 'muted' },
        4: { text: '退款处理中', cls: 'warn' },
        5: { text: '已退款', cls: 'muted' },
    };
    return map[Number(status)] || { text: '未知', cls: 'muted' };
}

/**
 * 记住推广邀请码：注册链接 ?invite=CODE 携带时落localStorage，注册提交时自动带上
 */
export function rememberInvite(url = location.hash || '') {
    const query = url.split('?')[1] || '';
    const code = new URLSearchParams(query).get('invite') || '';
    if (/^[A-Za-z0-9]{1,32}$/.test(code)) {
        try {
            localStorage.setItem('zz_shop_invite', code);
        } catch (e) {
            /* 隐私模式忽略 */
        }
    }
}

/**
 * 读取邀请码
 * @returns {string}
 */
export function inviteCode() {
    try {
        return localStorage.getItem('zz_shop_invite') || '';
    } catch (e) {
        return '';
    }
}

/**
 * 游客订单记忆（sessionStorage）：下单成功后保存订单号与查询密码，重复查看无需重输
 * 联系方式查单的订单没有密码，凭订单号即可回看。
 * @param {string} tradeNo 订单号
 * @param {string} password 查询密码（未开启自设密码的订单为空）
 */
export function rememberGuestOrder(tradeNo, password) {
    try {
        const list = JSON.parse(sessionStorage.getItem('zz_shop_orders') || '[]');
        const item = { trade_no: tradeNo, password, t: Date.now() };
        // 同一订单重复记录时用最新凭证（先查后付可能各记一次）
        const rest = list.filter((row) => row && row.trade_no !== tradeNo);
        rest.unshift(item);
        sessionStorage.setItem('zz_shop_orders', JSON.stringify(rest.slice(0, 10)));
    } catch (e) {
        /* 忽略 */
    }
}

/**
 * 弹出最近的游客订单（订单查询页快捷填充）
 * @returns {Object|null}
 */
export function lastGuestOrder() {
    try {
        const list = JSON.parse(sessionStorage.getItem('zz_shop_orders') || '[]');
        return list[0] || null;
    } catch (e) {
        return null;
    }
}

/**
 * 按订单号找回游客订单记忆（同一标签可能下过多笔订单，支付回跳必须按单号匹配）
 * @param {string} tradeNo
 * @returns {Object|null}
 */
export function findGuestOrder(tradeNo) {
    try {
        const list = JSON.parse(sessionStorage.getItem('zz_shop_orders') || '[]');
        return list.find((item) => item && item.trade_no === tradeNo) || null;
    } catch (e) {
        return null;
    }
}

/**
 * 复制文本到剪贴板（含老浏览器降级）
 * @param {string} text
 * @returns {Promise<boolean>}
 */
export async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch (e) {
        const input = document.createElement('textarea');
        input.value = text;
        document.body.appendChild(input);
        input.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(input);
        return ok;
    }
}

export const util = {
    toast,
    money,
    time,
    orderStatus,
    rememberInvite,
    inviteCode,
    rememberGuestOrder,
    lastGuestOrder,
    findGuestOrder,
    copyText,
};
