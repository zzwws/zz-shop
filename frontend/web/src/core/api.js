/**
 * 前台API请求封装
 * 约定：后端统一返回 {code:0,message,error,data}，失败抛出带code的Error，
 * 页面侧catch后直接展示错误信息；登录态经同源cookie自动携带（httponly，JS不可读）
 */
import { store, publishSessionEpoch } from './store.js';

const BASE = (window.__SHOP_BOOT__ && window.__SHOP_BOOT__.api) || '/api';

/**
 * 构造带code的请求错误
 * @param {string} msg 提示文案
 * @param {number} code 业务码
 * @returns {Error}
 */
function apiError(msg, code) {
    const e = new Error(msg || '操作失败');
    e.code = code || 0;
    e.apiError = true;
    return e;
}

/**
 * 统一请求入口
 * @param {string} method HTTP方法
 * @param {string} path 接口路径（不含/api前缀），如 'shop/list'
 * @param {Object} [data] 请求体（POST）
 * @param {Object} [query] 查询参数（GET）
 * @returns {Promise<Object>} data字段
 */
async function request(method, path, data, query, download = false) {
    // BASE与path之间强制补斜杠（endpoint习惯写不带前导斜杠的相对路径）
    let url = BASE + '/' + String(path).replace(/^\/+/, '');
    if (query) {
        const qs = Object.keys(query)
            .filter((k) => query[k] !== '' && query[k] !== undefined && query[k] !== null)
            .map((k) => encodeURIComponent(k) + '=' + encodeURIComponent(query[k]))
            .join('&');
        if (qs) {
            url += '?' + qs;
        }
    }
    const opt = {
        method,
        credentials: 'same-origin',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            Accept: 'application/json',
        },
    };
    if (method !== 'GET' && method !== 'HEAD') {
        if (data instanceof FormData) {
            // multipart 边界由浏览器生成，不能手动设置 Content-Type。
            opt.body = data;
        } else {
            opt.headers['Content-Type'] = 'application/json';
            opt.body = JSON.stringify(data || {});
        }
    }
    let res;
    let body;
    try {
        res = await fetch(url, opt);
        const contentType = String(res.headers.get('content-type') || '').toLowerCase();
        if (download && res.ok && !contentType.includes('json')) {
            return await res.blob();
        }
        body = await res.json();
    } catch (e) {
        // HTTP 401 即使没有有效的 JSON 响应，也必须清理登录态。
        if (!res || res.status !== 401) {
            throw apiError('网络异常，请稍后再试', 500);
        }
    }
    const message = body?.message || body?.error;
    // 未登录统一在此拦截：清空本地登录态并跳登录页（回调由 create.js 注册，带回跳地址）
    if (res.status === 401 || body?.code === 401) {
        store.user = null;
        if (store.onUnauthorized) {
            store.onUnauthorized();
        }
        throw apiError(message || '请先登录', 401);
    }
    if (!res.ok || body?.code !== 0) {
        // HTTP 409 优先保留给商品页刷新报价，其他业务码继续原样传递。
        throw apiError(message || '操作失败', res.status === 409 ? 409 : (body?.code || res.status));
    }
    return body.data;
}

// 所有会写入或清除同一 Cookie 的接口都使用同一把锁，避免退出/改密与登录交错覆盖。
const SESSION_WRITES = new Set([
    'auth/login', 'auth/register', 'auth/logout', 'auth/reset', 'user/password',
    'security/revoke', 'security/totpconfirm', 'security/totpdisable',
]);
let sessionQueue = Promise.resolve();

/** 锁持有到响应读完；Web Locks 在同源标签之间生效，旧环境仅保留同页顺序。 */
function queueSessionWrite(run) {
    if (window.navigator.locks?.request) {
        return window.navigator.locks.request('zz-shop-member-session', run);
    }
    // TODO 老浏览器或非安全上下文只有同页保护，跨标签并发仍可能需要重新登录。
    const next = sessionQueue.then(run);
    sessionQueue = next.catch(() => {});
    return next;
}

/** 只串行会话变更，普通请求不排队；广播发出时 Cookie 已由浏览器处理完毕。 */
function post(path, data) {
    const endpoint = String(path).replace(/^\/+/, '').split('?')[0].replace(/\/+$/, '').toLowerCase();
    if (!SESSION_WRITES.has(endpoint)) return request('POST', path, data);
    // 固定在提交瞬间的表单快照，防止排队时页面修改或清空原对象。
    const payload = { ...data };
    return queueSessionWrite(async () => {
        const result = await request('POST', path, payload);
        publishSessionEpoch();
        return result;
    });
}

export const api = {
    get: (path, query) => request('GET', path, null, query),
    post,
    /** 使用请求体传递订单凭证，避免密码出现在下载链接或服务器访问日志。 */
    download: (path, data) => request('POST', path, data, null, true),
};
