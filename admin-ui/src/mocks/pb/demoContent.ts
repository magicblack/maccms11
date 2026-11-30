/** 预览用演示数据（形状对齐 mac 标签输出） */

export type DemoVod = {
  vod_id: number
  vod_name: string
  vod_remarks: string
  vod_hits: number
  vod_duration: string
  type_name: string
}

const VOD_NAMES = [
  '星际远航',
  '迷雾追凶',
  '夏日重现',
  '江湖夜雨',
  '量子谜局',
  '长安十二时辰',
  '深海回声',
  '逆光之城',
  '无名之辈',
  '风起洛阳',
  '沉默证据',
  '云端之上',
]

export function demoVods(count: number): DemoVod[] {
  const n = Math.max(1, Math.min(12, count))
  return Array.from({ length: n }, (_, i) => ({
    vod_id: 1000 + i,
    vod_name: VOD_NAMES[i % VOD_NAMES.length],
    vod_remarks: i % 3 === 0 ? '更新至 12 集' : 'HD',
    vod_hits: 8000 + i * 1379,
    vod_duration: i % 2 ? '01:42:08' : '45:20',
    type_name: i % 2 ? '电影' : '连续剧',
  }))
}

export function escapeHtml(s: string): string {
  return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
}

const TOPIC_NAMES = ['年度必看', '悬疑精选', '治愈系', '科幻宇宙', '经典重温', '新人导演']

export function demoTopics(count: number): { topic_id: number; topic_name: string; topic_sub: string }[] {
  const n = Math.max(1, Math.min(8, count))
  return Array.from({ length: n }, (_, i) => ({
    topic_id: 200 + i,
    topic_name: TOPIC_NAMES[i % TOPIC_NAMES.length],
    topic_sub: `${3 + (i % 5)} 部影片 · ${800 + i * 120} 万浏览`,
  }))
}

export function topicCardHtml(t: { topic_id: number; topic_name: string; topic_sub: string }): string {
  return `<article class="pb-topic-card" data-mid="3" data-id="${t.topic_id}">
  <a class="pb-topic-card__pic" href="#" title="${escapeHtml(t.topic_name)}">
    <span class="pb-preview-demo-pic" aria-hidden="true"></span>
  </a>
  <div class="pb-topic-card__title"><a href="#">${escapeHtml(t.topic_name)}</a></div>
  <div class="pb-topic-card__meta">${escapeHtml(t.topic_sub)}</div>
</article>`
}

export function vodCardHtml(vo: DemoVod): string {
  const hits = vo.vod_hits > 9999 ? `${(vo.vod_hits / 10000).toFixed(1)}万` : String(vo.vod_hits)
  return `<article class="pb-vod-card" data-mid="1" data-id="${vo.vod_id}">
  <a class="pb-vod-card__pic" href="#" title="${escapeHtml(vo.vod_name)}">
    <span class="pb-preview-demo-pic" aria-hidden="true"></span>
    <span class="pb-vod-card__rm">${escapeHtml(vo.vod_remarks)}</span>
    <span class="pb-vod-card__duration">${escapeHtml(vo.vod_duration)}</span>
    <span class="pb-vod-card__mask">
      <span class="pb-vod-card__stats">
        <span class="pb-vod-card__stat pb-vod-card__stat--hits">${hits}</span>
      </span>
    </span>
  </a>
  <div class="pb-vod-card__title"><a href="#">${escapeHtml(vo.vod_name)}</a></div>
  <div class="pb-vod-card__meta">${escapeHtml(vo.type_name)} · 内地</div>
</article>`
}
