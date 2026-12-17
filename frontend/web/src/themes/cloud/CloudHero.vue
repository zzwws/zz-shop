<template>
    <section class="container intro-container" aria-labelledby="store-intro-title">
        <div class="store-intro">
            <div class="store-intro-copy">
                <h1 id="store-intro-title">{{ store.themeSettings.hero_title || store.site.shop_name || '欢迎光临' }}</h1>
                <p v-if="store.themeSettings.hero_sub">{{ store.themeSettings.hero_sub }}</p>
                <button class="browse-products" type="button" @click="browseProducts">
                    浏览商品 <span aria-hidden="true">→</span>
                </button>
            </div>
            <!-- 本地票券插画只作装饰，不占用商品封面或引入外部资源。 -->
            <svg class="store-intro-art" viewBox="0 0 224 118" fill="none" aria-hidden="true" focusable="false">
                <g transform="rotate(10 147 59)">
                    <path class="ticket-back" d="M104 25h98a7 7 0 0 1 7 7v15a9 9 0 0 0 0 18v15a7 7 0 0 1-7 7h-98a7 7 0 0 1-7-7V65a9 9 0 0 0 0-18V32a7 7 0 0 1 7-7Z" />
                    <path class="ticket-perforation" d="M178 30v52" />
                </g>
                <g transform="rotate(-8 84 69)">
                    <path class="ticket-front" d="M25 35h113a7 7 0 0 1 7 7v13a10 10 0 0 0 0 20v13a7 7 0 0 1-7 7H25a7 7 0 0 1-7-7V75a10 10 0 0 0 0-20V42a7 7 0 0 1 7-7Z" />
                    <path class="ticket-perforation" d="M114 40v50" />
                    <path class="ticket-stripes" d="M39 56v19m5-19v19m7-19v19m5-19v19m5-19v19m7-19v19m7-19v19m5-19v19m7-19v19" />
                </g>
            </svg>
        </div>
    </section>
</template>

<script>
export default {
    name: 'CloudHero',
    methods: {
        /** 用导航的实际高度留出空间；窄屏导航换行后也不会挡住商品标题。 */
        browseProducts() {
            const heading = document.getElementById('shop-catalog-title');
            if (!heading) return;
            const headerHeight = document.querySelector('.shop-header')?.getBoundingClientRect().height ?? 0;
            const top = window.scrollY + heading.getBoundingClientRect().top - headerHeight - 16;
            heading.focus({ preventScroll: true });
            window.scrollTo({ top, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
        },
    },
};
</script>
