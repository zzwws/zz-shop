<!-- ui-empty：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div class="ui-empty">
        <div class="ui-empty-icon">◌</div>
        <div class="ui-empty-text">{{ text }}</div>
        <slot></slot>
    </div>
</template>

<script>
/**
 * 组件 ui-empty
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'ui-empty',
    props: {
        text: {
            type: String,
            default: '暂无数据',
        },
    },
};
</script>
