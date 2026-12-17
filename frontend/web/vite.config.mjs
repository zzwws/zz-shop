import { defineConfig, loadEnv } from 'vite';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'node:path';

/** 开发服务器复用商城接口和静态资源，生产主题构建仍由 build.mjs 负责。 */
export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const backend = env.VITE_BACKEND_URL || 'http://shop.cn';

    return {
        plugins: [vue()],
        resolve: { alias: { '@': resolve(import.meta.dirname, 'src') } },
        server: {
            host: '127.0.0.1',
            proxy: {
                '/api': { target: backend, changeOrigin: true },
                '/static': { target: backend, changeOrigin: true },
                '/upload': { target: backend, changeOrigin: true },
            },
        },
    };
});
