<!-- ui-pagination：由旧版运行时组件迁移，逻辑未变 -->
<template>
    <div v-if="total > 1" class="pager">
        <a class="pager-item" :class="{ disabled: page <= 1 }" @click="go(page - 1)">‹</a
        ><a v-for="p in pages" :key="p" class="pager-item" :class="{ active: p === page }" @click="go(p)">{{ p }}</a
        ><a class="pager-item" :class="{ disabled: page >= total }" @click="go(page + 1)">›</a>
    </div>
</template>

<script>
/**
 * 组件 ui-pagination
 * store/util 由全局mixin注入（见 src/app/create.js）
 */
export default {
    name: 'ui-pagination',
    props: {
        page: Number,
        limit: Number,
        count: Number,
    },
    emits: ['change'],
    computed: {
        total: function () {
            return Math.max(1, Math.ceil((this.count || 0) / (this.limit || 20)));
        },
        pages: function () {
            // 最多展示7个页码，超出时以当前页为中心截取
            var total = this.total,
                cur = this.page,
                arr = [];
            var start = Math.max(1, Math.min(cur - 3, total - 6));
            var end = Math.min(total, start + 6);
            for (var i = start; i <= end; i++) {
                arr.push(i);
            }
            return arr;
        },
    },
    methods: {
        go: function (p) {
            if (p < 1 || p > this.total || p === this.page) {
                return;
            }
            this.$emit('change', p);
        },
    },
};
</script>
