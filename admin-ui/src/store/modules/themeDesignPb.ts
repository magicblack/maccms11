import { defineStore } from 'pinia'
import type { PbBlock } from '@/views/theme_design/types'
import { blockIdForPath, pathForBlockId } from '@/views/theme_design/page-builder/usePbMockPreview'

/** Page Builder 编辑态（Mock / SPA 预览）；page 树 M1 用扁平 blocks 对齐 homepage_blocks */
export const useThemeDesignPbStore = defineStore('themeDesignPb', {
  state: () => ({
    theme: 'spike',
    route: 'index/index',
    blocks: [] as PbBlock[],
    selectedId: null as string | null,
    previewRev: 0,
  }),
  getters: {
    selectedPath(state): string | null {
      return pathForBlockId(state.blocks, state.selectedId)
    },
    enabledBlocks(state): PbBlock[] {
      return state.blocks.filter((b) => b.enabled)
    },
  },
  actions: {
    setContext(theme: string, route: string) {
      this.theme = theme
      this.route = route
    },
    setBlocks(blocks: PbBlock[]) {
      this.blocks = blocks.map((b) => ({ ...b, props: { ...(b.props || {}) } }))
    },
    selectId(id: string | null) {
      this.selectedId = id
    },
    selectPath(path: string) {
      this.selectedId = blockIdForPath(this.blocks, path)
    },
    setPreviewRev(rev: number) {
      this.previewRev = rev
    },
  },
})
