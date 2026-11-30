/**
 * 漫画章节：V11 `chapter_sources` 与 V10 编辑框文本互转。
 *
 * V10 的 `manga_chapter_from` / `manga_chapter_url` 是 `$$$` 分来源、`#` 分话、
 * `名称$地址` 分字段的文本；V11 详情是结构化的 `chapter_sources`，图片章节
 * 把图片放在 `pages`、`url` 为空。编辑框只负责文本字段，保存时必须把原
 * `sid` / `nid` / `pages` 一并带回，否则后端全量替换会丢章节。
 */

type MangaChapterV11 = {
  nid?: number
  name: string
  url: string
  pages?: string[]
}

export type MangaChapterSourceV11 = {
  sid?: number
  name: string
  chapters: MangaChapterV11[]
}

function playUrlStringToEntries(url: string): { name: string; url: string }[] {
  if (!url.trim()) return []
  return url.split('#').filter(Boolean).map((part) => {
    const idx = part.indexOf('$')
    if (idx === -1) return { name: '', url: part }
    return { name: part.slice(0, idx), url: part.slice(idx + 1) }
  })
}

export function chapterSourcesToV10(sources: MangaChapterSourceV11[] | undefined): {
  manga_chapter_from: string
  manga_chapter_url: string
} {
  const list = sources || []
  if (!list.length) {
    return { manga_chapter_from: '', manga_chapter_url: '' }
  }
  const from = list.map((s) => s.name || '').join('$$$')
  // 图片章节的 url 为空、正文在 pages 里；这里必须保留 `名称$` 这一项，
  // 否则保存时重新解析会得到空章节，后端全量替换就删光了 manga_chapter。
  const url = list
    .map((s) => (s.chapters || []).map((c) => `${c.name || ''}$${c.url || ''}`).join('#'))
    .join('$$$')
  return { manga_chapter_from: from, manga_chapter_url: url }
}

export function v10ChaptersToSources(fromRaw: string, urlRaw: string): MangaChapterSourceV11[] {
  const fromParts = fromRaw ? fromRaw.split('$$$') : ['']
  const urlParts = urlRaw ? urlRaw.split('$$$') : []
  const maxLen = Math.max(fromParts.length, urlParts.length, 1)
  const sources: MangaChapterSourceV11[] = []
  for (let i = 0; i < maxLen; i += 1) {
    const name = (fromParts[i] ?? '').trim()
    const urlSeg = urlParts[i] ?? ''
    const chapters = playUrlStringToEntries(urlSeg).map((e) => ({
      name: e.name,
      url: e.url,
      pages: [] as string[],
    }))
    if (!name && !chapters.length) continue
    sources.push({ name: name || `source${i + 1}`, chapters })
  }
  return sources
}

/**
 * 新旧章节按「名称 + 地址」做保序对齐（最长公共子序列），返回 fresh[j] 对应的旧章节下标（-1 为无）。
 * 只用名称会把重名章节（两个「番外」、v10 导入的空名称）挂错：删掉前一个「番外」时，后一个会挂上前一个的图片。
 * 公共前后缀先直接对上，中间段过大（> 4e6 格）时退化为按顺序取第一个未用的同名章节。
 */
function alignChapters(prev: MangaChapterV11[], fresh: MangaChapterV11[]): number[] {
  const key = (c: MangaChapterV11) => `${c.name}\u0000${c.url}`
  const out = new Array<number>(fresh.length).fill(-1)
  let lo = 0
  while (lo < prev.length && lo < fresh.length && key(prev[lo]) === key(fresh[lo])) {
    out[lo] = lo
    lo += 1
  }
  let pe = prev.length
  let fe = fresh.length
  while (pe > lo && fe > lo && key(prev[pe - 1]) === key(fresh[fe - 1])) {
    pe -= 1
    fe -= 1
    out[fe] = pe
  }
  const m = pe - lo
  const n = fe - lo
  if (m === 0 || n === 0) return out
  if (m * n > 4_000_000) {
    const used = new Set<number>()
    for (let j = lo; j < fe; j += 1) {
      for (let i = lo; i < pe; i += 1) {
        if (!used.has(i) && key(prev[i]) === key(fresh[j])) {
          used.add(i)
          out[j] = i
          break
        }
      }
    }
    return out
  }
  const w = n + 1
  const dp = new Uint32Array((m + 1) * w)
  for (let i = m - 1; i >= 0; i -= 1) {
    for (let j = n - 1; j >= 0; j -= 1) {
      dp[i * w + j] = key(prev[lo + i]) === key(fresh[lo + j])
        ? dp[(i + 1) * w + j + 1] + 1
        : Math.max(dp[(i + 1) * w + j], dp[i * w + j + 1])
    }
  }
  let i = 0
  let j = 0
  while (i < m && j < n) {
    if (key(prev[lo + i]) === key(fresh[lo + j])) {
      out[lo + j] = lo + i
      i += 1
      j += 1
    } else if (dp[(i + 1) * w + j] >= dp[i * w + j + 1]) {
      i += 1
    } else {
      j += 1
    }
  }
  return out
}

/**
 * 编辑章节文案时保留 sid/nid/pages：来源按下标对应；章节按「名称 + 地址」保序对齐（{@link alignChapters}），
 * 章节数没变时，对不上的再按下标兜底（只改名的情况）。章节数变了（增删）时不按下标兜底——否则删掉第一话后，
 * 第二话会挂上第一话的 nid 与图片，原图片被静默替换。
 *
 * 已知限制：章节数不变、同时既调换顺序又改名时，按下标兜底会把图片挂到调换后的位置上；编辑框只有文本，
 * 区分不了「改名」与「换位」。
 */
export function v10ChaptersToSourcesWithPreserve(
  fromRaw: string,
  urlRaw: string,
  preserved?: MangaChapterSourceV11[] | null,
): MangaChapterSourceV11[] {
  const fresh = v10ChaptersToSources(fromRaw, urlRaw)
  if (!preserved?.length) return fresh
  return fresh.map((src, i) => {
    const prev = preserved[i]
    const sid = prev?.sid
    const prevChapters = prev?.chapters || []
    const matched = alignChapters(prevChapters, src.chapters)
    const used = new Set(matched.filter((k) => k >= 0))
    const sameCount = prevChapters.length === src.chapters.length
    const chapters = src.chapters.map((ch, j) => {
      let k = matched[j]
      if (k < 0 && sameCount && !used.has(j)) {
        k = j
        used.add(j)
      }
      const prevCh = k >= 0 ? prevChapters[k] : undefined
      return {
        name: ch.name,
        url: ch.url,
        pages: prevCh?.pages?.length ? [...prevCh.pages] : ch.pages,
        nid: prevCh?.nid,
      }
    })
    const out: MangaChapterSourceV11 = { name: src.name, chapters }
    if (sid != null && sid > 0) out.sid = sid
    return out
  })
}
