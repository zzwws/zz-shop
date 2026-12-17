/**
 * Vite 公共配置：前台按主题出独立 bundle（js+css 单文件），产物直接落主题目录
 */
import vue from '@vitejs/plugin-vue';
import { resolve } from 'path';

/**
 * 生成单个主题的构建配置
 * @param {string} theme 主题目录名
 * @param {boolean} watch 是否开启rollup监听（改动自动重建）
 */
export function makeConfig(theme, watch) {
    return {
        configFile: false,
        root: resolve(import.meta.dirname, 'src'),
        base: './',
        plugins: [vue()],
        resolve: {
            alias: {
                '@': resolve(import.meta.dirname, 'src'),
            },
        },
        build: {
            outDir: resolve(import.meta.dirname, '../../public/static/web/themes/' + theme),
            // 不清空目录：保留历史产物以外的文件（config.json 由 build.mjs 同步）
            emptyOutDir: false,
            cssCodeSplit: false,
            minify: true,
            watch: watch ? {} : undefined,
            rollupOptions: {
                // 主题源码入口：src/themes/{theme}/index.js（引入主题CSS + createShopApp）
                input: resolve(import.meta.dirname, 'src/themes/' + theme + '/index.js'),
                output: {
                    // 单入口单文件：bundle.js + bundle.css
                    entryFileNames: 'bundle.js',
                    chunkFileNames: 'bundle-chunk.js',
                    assetFileNames: 'bundle.[ext]',
                },
            },
        },
    };
}
