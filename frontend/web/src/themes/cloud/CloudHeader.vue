<template>
    <!-- 复用默认页头（局部引入避免与全局注册的同名覆盖组件递归），仅在 actions 插槽补亮/暗切换按钮 -->
    <shop-header>
        <template #actions>
            <button
                type="button"
                class="nav-link mode-toggle"
                :title="isDark ? '切换为亮色' : '切换为暗色'"
                :aria-label="isDark ? '切换为亮色' : '切换为暗色'"
                @click="toggleMode"
            >
                {{ isDark ? '☀' : '☾' }}
            </button>
        </template>
    </shop-header>
</template>

<script>
/**
 * cloud 主题页头覆盖：在默认页头的 actions 插槽注入亮/暗模式切换
 * 模式记忆在 localStorage（zz_shop_mode），body[data-mode=dark] 驱动主题CSS变量切换
 */
import ShopHeader from '../../components/ShopHeader.vue';

const MODE_KEY = 'zz_shop_mode';

export default {
    name: 'CloudHeader',
    components: { ShopHeader },
    data() {
        return { isDark: false };
    },
    created() {
        // 挂载前恢复上次选择的模式：首帧即正确配色，不闪白
        try {
            this.isDark = localStorage.getItem(MODE_KEY) === 'dark';
        } catch (e) {
            this.isDark = false;
        }
        document.body.setAttribute('data-mode', this.isDark ? 'dark' : 'light');
    },
    methods: {
        /** 亮/暗模式切换并记忆 */
        toggleMode() {
            this.isDark = !this.isDark;
            document.body.setAttribute('data-mode', this.isDark ? 'dark' : 'light');
            try {
                localStorage.setItem(MODE_KEY, this.isDark ? 'dark' : 'light');
            } catch (e) {
                /* 隐私模式忽略 */
            }
        },
    },
};
</script>
