/**
 * cloud 主题入口
 * 职责：引入主题样式、提供亮暗切换页头和首页标语
 * 模板设置（强调色/标语）由 create.js 统一在 init 后应用（core/theme.js）
 */
import './theme.css';
import './item.css';
import { createShopApp } from '../../app/create.js';
import CloudHeader from './CloudHeader.vue';
import './home.css';
import CloudHero from './CloudHero.vue';

createShopApp({
    overrides: {
        'shop-header': CloudHeader,
    },
    hero: CloudHero,
});
