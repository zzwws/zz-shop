import type { RouteRecordRaw } from 'vue-router';

const pages = import.meta.glob('#/views/shop/**/*.vue');

/** 按视图路径取页面组件，菜单增删只需调整视图文件。 */
function shopView(view: string) {
  return Object.entries(pages).find(([path]) => path.endsWith(`/views/shop/${view}.vue`))?.[1] as
    | (() => Promise<any>)
    | undefined;
}

/** 将菜单、页面和后端权限节点放在同一处，避免路由与授权名单各自维护。 */
function shopRoute(resource: string, title: string, icon: string, view: string): RouteRecordRaw {
  return {
    component: shopView(view) as () => Promise<any>,
    meta: {
      authNode: `shop.${resource}/${resource === 'config' ? 'edit' : 'index'}`,
      // 状态是列表筛选条件，不为同一个待办列表开多个标签页。
      fullPathKey: !['order', 'withdraw', 'ticket'].includes(resource),
      icon,
      title,
    },
    name: `Shop-${resource}`,
    path: resource,
  };
}

/**
 * 迟到支付与佣金冲销挂在订单控制器下（节点 shop.order/latepay、shop.order/commissionreversal），
 * 与订单列表共享业务归属，但各自是独立页面，因此单独声明节点而不套用 shopRoute 的 index 约定。
 */
function reconRoute(name: string, title: string, icon: string, view: string, authNode: string): RouteRecordRaw {
  return {
    component: shopView(view) as () => Promise<any>,
    meta: { authNode, fullPathKey: true, icon, title },
    name,
    // 视图路径形如 trade/latepay/index，二级目录即对外路径。
    path: view.split('/')[1] as string,
  };
}

const routes: RouteRecordRaw[] = [
  {
    name: 'ShopCatalog', path: '/shop/catalog',
    meta: { title: 'page.shop.catalog', icon: 'lucide:package', order: 10 },
    children: [
      shopRoute('commodity', 'page.shop.commodity', 'lucide:package-open', 'catalog/commodity'),
      shopRoute('category', 'page.shop.category', 'lucide:folders', 'catalog/category'),
      shopRoute('card', 'page.shop.card', 'lucide:credit-card', 'catalog/card'),
      shopRoute('coupon', 'page.shop.coupon', 'lucide:ticket-percent', 'catalog/coupon'),
    ],
  },
  {
    name: 'ShopTrade', path: '/shop/trade',
    meta: { title: 'page.shop.trade', icon: 'lucide:wallet', order: 20 },
    children: [
      shopRoute('order', 'page.shop.order', 'lucide:shopping-bag', 'trade/order/index'),
      reconRoute('Shop-latepay', 'page.shop.latepay', 'lucide:circle-alert', 'trade/latepay/index', 'shop.order/latepay'),
      reconRoute('Shop-reversal', 'page.shop.reversal', 'lucide:undo-2', 'trade/reversal/index', 'shop.order/commissionreversal'),
      shopRoute('bill', 'page.shop.bill', 'lucide:receipt-text', 'trade/bill/index'),
      shopRoute('recharge', 'page.shop.recharge', 'lucide:circle-plus', 'trade/recharge/index'),
      shopRoute('withdraw', 'page.shop.withdraw', 'lucide:banknote', 'trade/withdraw/index'),
      shopRoute('pay', 'page.shop.pay', 'lucide:credit-card', 'trade/pay/index'),
    ],
  },
  {
    name: 'ShopOperations', path: '/shop/operations',
    meta: { title: 'page.shop.operations', icon: 'lucide:store', order: 30 },
    children: [
      shopRoute('user', 'page.shop.user', 'lucide:users', 'operations/user/index'),
      shopRoute('level', 'page.shop.level', 'lucide:award', 'operations/level/index'),
      shopRoute('ticket', 'page.shop.ticket', 'lucide:messages-square', 'operations/ticket/index'),
      shopRoute('message', 'page.shop.message', 'lucide:megaphone', 'operations/message/index'),
      shopRoute('config', 'page.shop.config', 'lucide:settings', 'operations/config/index'),
    ],
  },
];

export default routes;
