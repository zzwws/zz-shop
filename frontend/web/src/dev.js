/** 开发服务器默认加载 cloud 主题；通过 VITE_SHOP_THEME 选择其他主题。 */
const theme = import.meta.env.VITE_SHOP_THEME || 'cloud';
const themes = import.meta.glob('./themes/*/index.js');
const loadTheme = themes[`./themes/${theme}/index.js`];

if (!loadTheme) {
    throw new Error(`未找到主题：${theme}`);
}

loadTheme();
