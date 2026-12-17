import lucideIcons from '@iconify/json/json/lucide.json';

// 覆盖安装脚本中的历史菜单及快捷入口图标，不改变存储值。
const legacyIconMap: Record<string, string> = {
  'arrow-circle-right': 'circle-arrow-right',
  asterisk: 'settings',
  bell: 'bell',
  bitbucket: 'user-cog',
  'bitbucket-square': 'user-cog',
  circle: 'network',
  'cloud-upload': 'folder-up',
  cog: 'settings-2',
  cogs: 'settings',
  commenting: 'messages-square',
  comments: 'messages-square',
  'credit-card': 'credit-card',
  'credit-card-alt': 'credit-card',
  cube: 'package',
  envelope: 'megaphone',
  exchange: 'banknote',
  'id-badge': 'id-card',
  'level-up': 'award',
  list: 'list-tree',
  'list-alt': 'shopping-bag',
  'list-ul': 'receipt-text',
  money: 'circle-plus',
  shield: 'shield-check',
  'shopping-bag': 'shopping-bag',
  sitemap: 'building-2',
  'th-large': 'folders',
  ticket: 'ticket-percent',
  tree: 'list-tree',
  user: 'users',
  users: 'users',
  wrench: 'settings',
};

/** 将已知历史图标映射到 Lucide，未知值使用调用方的默认图标。 */
export function resolveConfiguredIcon(value: unknown, fallback = 'lucide:circle'): string {
  const icon = typeof value === 'string' ? value.trim() : '';
  const legacyName = icon.split(/\s+/).find((part) => /^fa-[a-z0-9-]+$/.test(part))?.slice(3)
    ?? (icon.startsWith('fa:') ? icon.slice(3) : '');
  const resolved = legacyName ? `lucide:${legacyIconMap[legacyName] ?? ''}` : icon;
  const [prefix, name, extra] = resolved.split(':');
  return prefix === 'lucide' && !extra && name
    && (Object.prototype.hasOwnProperty.call(lucideIcons.icons, name)
      || Object.prototype.hasOwnProperty.call(lucideIcons.aliases ?? {}, name))
    ? resolved
    : fallback;
}
