import { defineStore } from 'pinia';
import { fetchUnreadCounts, markUnreadRead, type UnreadCounts, type UnreadKind } from '@/api/adminUnread';

interface UnreadState {
  counts: Partial<Record<UnreadKind, number>>;
  total: number;
  loaded: boolean;
}

/**
 * ：顶栏未读提醒计数。接口失败一律静默保留上次计数（铃铛不能影响页面），401 由 http 层回登录页。
 */
export const useUnreadStore = defineStore('unread', {
  state: (): UnreadState => ({
    counts: {},
    total: 0,
    loaded: false,
  }),
  actions: {
    apply(data: UnreadCounts) {
      this.counts = data.counts ?? {};
      this.total = data.total ?? 0;
      this.loaded = true;
    },
    /** 刷新计数，返回新增条数（首次加载返回 0，不算「新来」）。 */
    async refresh(): Promise<number> {
      const before = this.loaded ? this.total : null;
      try {
        this.apply(await fetchUnreadCounts());
      } catch {
        return 0;
      }
      return before === null ? 0 : Math.max(0, this.total - before);
    },
    /** 列表页加载成功后调用（同 v10「打开列表即已读」）；没有该类权限或失败静默。 */
    async markRead(kind: UnreadKind) {
      if (this.loaded && this.counts[kind] === undefined) return;
      try {
        this.apply(await markUnreadRead(kind));
      } catch {
        /* 无该类权限（403）或网络失败：不影响列表页 */
      }
    },
  },
});
