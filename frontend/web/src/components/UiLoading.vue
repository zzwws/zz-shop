<!-- ui-loading：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="ui-loading">
        <span class="ui-loading-dot"></span><span class="ui-loading-dot"></span
        ><span class="ui-loading-dot"></span> 加载中...
    </div>
</template>

<script>
/**
 * 组件 ui-loading
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'ui-loading',
};
</script>
