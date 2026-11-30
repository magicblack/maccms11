/** 跨 iframe 拖放：坐标与落点（对齐 mac10 page-builder.js 思路） */

export function getPreviewDocument(iframe: HTMLIFrameElement | null): Document | null {
  if (!iframe) return null
  try {
    return iframe.contentDocument || iframe.contentWindow?.document || null
  } catch {
    return null
  }
}

export function iframeElParentRect(iframe: HTMLIFrameElement, el: Element): DOMRect {
  const iframeRect = iframe.getBoundingClientRect()
  const elRect = el.getBoundingClientRect()
  return new DOMRect(
    elRect.left - iframeRect.left + iframe.contentWindow!.scrollX,
    elRect.top - iframeRect.top + iframe.contentWindow!.scrollY,
    elRect.width,
    elRect.height,
  )
}

export type DropInsertTarget = {
  index: number
  valid: boolean
  lineTop: number
}

/** 在 content 区 .pb-block-host 之间找插入下标（仅顶层数字 path） */
export function resolveContentDropTarget(
  iframe: HTMLIFrameElement,
  clientX: number,
  clientY: number,
): DropInsertTarget {
  const doc = getPreviewDocument(iframe)
  const frame = iframe.closest('.td-pb-preview-frame') as HTMLElement | null
  if (!doc || !frame) {
    return { index: 0, valid: false, lineTop: 0 }
  }

  const iframeRect = iframe.getBoundingClientRect()
  const localY = clientY - iframeRect.top + (iframe.contentWindow?.scrollY || 0)

  const hosts = [...doc.querySelectorAll('.pb-block-host[data-pb-path]')].filter((el) => {
    const p = el.getAttribute('data-pb-path') || ''
    return /^\d+$/.test(p)
  }) as HTMLElement[]

  hosts.sort((a, b) => {
    const pa = Number(a.getAttribute('data-pb-path'))
    const pb = Number(b.getAttribute('data-pb-path'))
    return pa - pb
  })

  if (!hosts.length) {
    return { index: 0, valid: true, lineTop: 48 }
  }

  for (let i = 0; i < hosts.length; i++) {
    const r = iframeElParentRect(iframe, hosts[i])
    const mid = r.top + r.height / 2
    if (localY < mid) {
      return { index: i, valid: true, lineTop: r.top - 2 }
    }
  }

  const last = iframeElParentRect(iframe, hosts[hosts.length - 1])
  return { index: hosts.length, valid: true, lineTop: last.top + last.height + 4 }
}

export function pointerOverIframe(iframe: HTMLIFrameElement, clientX: number, clientY: number): boolean {
  const r = iframe.getBoundingClientRect()
  return clientX >= r.left && clientX <= r.right && clientY >= r.top && clientY <= r.bottom
}
