/**
 * 新建主题脚手架：复制 plain 主题源码为起点，改写 config.json 的标识信息
 * 用法：pnpm new-theme <目录名> "<标题>" "<描述>"
 */
import { mkdirSync, cpSync, readFileSync, writeFileSync, existsSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const here = dirname(fileURLToPath(import.meta.url));
const themesDir = resolve(here, '../src/themes');

const [name, title, description] = process.argv.slice(2);
if (!name || !/^[a-z][a-z0-9-]*$/.test(name)) {
    console.error('用法：node scripts/new-theme.mjs <目录名(小写字母开头)> "<标题>" "<描述>"');
    process.exit(1);
}
const target = resolve(themesDir, name);
if (existsSync(target)) {
    console.error('主题已存在：' + name);
    process.exit(1);
}

// 以 plain（无组件覆盖的纯皮肤主题）为模板复制
cpSync(resolve(themesDir, 'plain'), target, { recursive: true });

const configPath = resolve(target, 'config.json');
const config = JSON.parse(readFileSync(configPath, 'utf-8'));
config.name = name;
config.title = title || name;
config.description = description || '';
writeFileSync(configPath, JSON.stringify(config, null, 2) + '\n');

console.log('[new-theme] 已创建 src/themes/' + name + '，执行 pnpm build ' + name + ' 即可出包');
