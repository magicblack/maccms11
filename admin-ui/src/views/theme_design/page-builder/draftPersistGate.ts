/**
 * ：可视化编辑「打开不写草稿」。
 *
 * 预览 iframe 由服务端按草稿渲染，所以画布改动要先写草稿才看得到（v10 `page-builder.js` 的 `scheduleAutoSave` 同理）；
 * 但打开页面、换页时画布是从草稿读出来的，内容和草稿里一样，写回去只会改草稿的更新时间（v10 hydrate 期间 `loading=true` 不触发自动保存）。
 *
 * 做法：每个「主题 + 路由」第一次看到的内容当作草稿里已有的那份，只记下、不写；之后内容和记下的不同才写，写完更新记录。
 * 纯函数，供 node 测试（`tests/js/admin-ui-pb-open-readonly-issue1420.test.mjs`）。
 */
export function createDraftPersistGate(): (key: string, content: string) => boolean {
  const known = new Map<string, string>()
  return (key, content) => {
    const prev = known.get(key)
    known.set(key, content)
    return prev !== undefined && prev !== content
  }
}
