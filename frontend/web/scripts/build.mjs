/**
 * 按主题循环构建：扫描 web/src/themes 各子目录的 config.json 得到主题清单，
 * 每主题独立构建出 bundle.js + bundle.css 落到 public/static/web/themes/{theme}/，
 * 并把主题源码目录的 config.json 一并复制过去（后台读取模板声明用）
 * 用法：pnpm build [主题名] [--watch]   watch模式：源码改动自动重建，刷新页面即见
 */
import { readdirSync, existsSync, copyFileSync, mkdirSync, watchFile } from 'fs';
import { build } from 'vite';
import { makeConfig } from '../vite.base.mjs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const here = dirname(fileURLToPath(import.meta.url));
const srcThemesDir = resolve(here, '../src/themes');
const outThemesDir = resolve(here, '../../../public/static/web/themes');
const watch = process.argv.includes('--watch');
const only = process.argv.slice(2).find((arg) => !arg.startsWith('--')); // 可传主题名只构建单个主题

const themes = readdirSync(srcThemesDir).filter(function (name) {
    return existsSync(resolve(srcThemesDir, name, 'config.json')) && (!only || name === only);
});
if (!themes.length) {
    console.error('未找到可构建的主题' + (only ? '：' + only : ''));
    process.exit(1);
}

/**
 * 构建失败统一出口（watch模式下进程常驻，必须显式捕获否则静默退出）
 * @param {Error} err
 */
function fail(err) {
    console.error('[build] 构建失败：', err);
    process.exit(1);
}

/** 同步后台读取的主题声明；它不属于 Vite 模块依赖，需要独立监听。 */
function syncThemeConfig(theme) {
    mkdirSync(resolve(outThemesDir, theme), { recursive: true });
    copyFileSync(resolve(srcThemesDir, theme, 'config.json'), resolve(outThemesDir, theme, 'config.json'));
}

for (const theme of themes) {
    console.log('[build] theme: ' + theme + (watch ? '（watch模式）' : ''));
    const result = await build(makeConfig(theme, watch)).catch(fail);
    syncThemeConfig(theme);
    if (watch) {
        result.on('event', (event) => {
            if (event.code === 'ERROR') console.error('[build] ' + theme, event.error);
        });
        watchFile(resolve(srcThemesDir, theme, 'config.json'), (current) => {
            if (current.nlink) syncThemeConfig(theme);
        });
    }
}
console.log(watch ? '[build] watch 运行中，改动自动重建，Ctrl+C 结束' : '[build] 全部完成');
