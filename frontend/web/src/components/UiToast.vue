<!-- ui-toast：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="toast-box">
        <transition-group name="toast-fade"
            ><div v-for="t in store.toasts" :key="t.id" class="toast" :class="'toast-' + t.type">
                {{ t.msg }}
            </div></transition-group
        >
    </div>
</template>

<script>
/**
 * 组件 ui-toast
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'ui-toast',
};
</script>
