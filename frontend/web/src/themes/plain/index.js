/**
 * plain（简约清爽）主题入口
 * 页面组件全部继承核心默认实现，仅引入主题CSS做皮肤差异化；
 * 强调色等模板设置由 create.js 统一应用（core/theme.js）
 */
import './theme.css';
import { createShopApp } from '../../app/create.js';

createShopApp({});
