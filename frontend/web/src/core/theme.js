/**
 * 模板设置应用：把后台「店铺配置 → 模板设置」下发的键值落到 CSS 变量 / 文档标题
 * 所有主题共用：accent 强调色 → --accent / --accent-deep / --accent-soft，店铺名 → document.title
 */

/**
 * 颜色变暗/变亮（用于推导 hover 态与浅色底）
 * @param {string} hex #RRGGBB
 * @param {number} amt 负数变暗正数变亮（0-1）
 * @returns {string}
 */
export function shade(hex, amt) {
    const n = String(hex).replace('#', '');
    if (n.length !== 6) {
        return hex;
    }
    const f = (v) => {
        v = Math.max(0, Math.min(255, Math.round(v * (1 + amt))));
        return ('0' + v.toString(16)).slice(-2);
    };
    return '#' + f(parseInt(n.slice(0, 2), 16)) + f(parseInt(n.slice(2, 4), 16)) + f(parseInt(n.slice(4, 6), 16));
}

/**
 * hex转rgba字符串（用于强调色的浅色底）
 * @param {string} hex
 * @param {number} alpha 0-1
 * @returns {string}
 */
export function hexToRgba(hex, alpha) {
    const n = String(hex).replace('#', '');
    if (n.length !== 6) {
        return hex;
    }
    return (
        'rgba(' +
        parseInt(n.slice(0, 2), 16) +
        ',' +
        parseInt(n.slice(2, 4), 16) +
        ',' +
        parseInt(n.slice(4, 6), 16) +
        ',' +
        alpha +
        ')'
    );
}

/**
 * 校验并规范化颜色值：仅接受 #RGB / #RRGGBB（后台手输颜色可能是任意字符串，非法值直接忽略走主题默认色）
 * @param {string} val
 * @returns {string|null} 规范成 #RRGGBB，非法返回 null
 */
export function normalizeColor(val) {
    const v = String(val || '').trim();
    let n = /^#([0-9a-f]{3})$/i.test(v)
        ? v
              .slice(1)
              .split('')
              .map((c) => c + c)
              .join('')
        : v.replace('#', '');
    return /^[0-9a-f]{6}$/i.test(n) ? '#' + n.toLowerCase() : null;
}

/**
 * 应用模板设置（init 接口的 theme_settings + 站点信息就绪后调用）
 * @param {Object} store 全局状态
 */
export function applyThemeSettings(store) {
    const accent = normalizeColor(store.themeSettings && store.themeSettings.accent);
    if (accent) {
        const rootStyle = document.documentElement.style;
        rootStyle.setProperty('--accent', accent);
        // 强调色加深12%作为hover态，浅色底用12%透明度（两套主题CSS变量约定一致）
        rootStyle.setProperty('--accent-deep', shade(accent, -0.12));
        rootStyle.setProperty('--accent-soft', hexToRgba(accent, 0.12));
    }
    if (store.site && store.site.title) {
        document.title = store.site.title;
    }
}
