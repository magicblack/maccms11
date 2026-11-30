import { addCollection, type IconifyJSON } from '@iconify/vue';

import shellAntDesign from './shell-icons.json';

/**
 * 壳层图标类型放宽为 string，避免入口为类型再静态拉进全量 @iconify-json。
 * 实际用到的壳层图标见 shell-icons.json（扫自 src 中的 ant-design:*）。
 */
export type DefaultIconsType = string;

/** IconPicker 分类名 → Iconify 集合（仅懒加载后有全量） */
export type IconCollectionsMap = Record<string, IconifyJSON>;

let shellRegistered = false;
let fullLoadPromise: Promise<IconCollectionsMap> | null = null;

/**
 * 入口调用：只注册壳层子集（离线/内网可用），禁止同步 import 全量 ep/ant-design JSON。
 */
export const setupIcons = () => {
  if (shellRegistered) return;
  addCollection(shellAntDesign as IconifyJSON);
  shellRegistered = true;
};

/**
 * IconPicker 打开时再拉全量 ep + ant-design，并 addCollection。
 * 入口不得静态依赖此函数的动态 import 目标之外的路径。
 */
export function loadFullIconCollections(): Promise<IconCollectionsMap> {
  if (!fullLoadPromise) {
    fullLoadPromise = (async () => {
      const [{ default: ep }, { default: antDesign }] = await Promise.all([
        import('@iconify-json/ep/icons.json'),
        import('@iconify-json/ant-design/icons.json'),
      ]);
      addCollection(ep as IconifyJSON);
      addCollection(antDesign as IconifyJSON);
      return {
        'Ant Design': antDesign as IconifyJSON,
        'Element Plus': ep as IconifyJSON,
      };
    })();
  }
  return fullLoadPromise;
}
