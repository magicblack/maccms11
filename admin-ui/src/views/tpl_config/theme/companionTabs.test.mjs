import assert from 'node:assert/strict'
import {
  companionBlocks,
  companionFieldsetBucket,
  companionSavePlan,
  companionTabs,
  isBuiltinThemeTab,
  COMPANION_SECTION_DOWNLOAD,
  COMPANION_SECTION_SHORT_DRAMA,
  COMPANION_SECTION_MIDNIGHT,
  COMPANION_SECTION_HOME,
  COMPANION_SECTION_AI,
  WATCH_CALENDAR_FIELDSET_LEGEND_KEY,
  WATCH_CALENDAR_SECTION_AUTO_KEY,
  WATCH_CALENDAR_SECTION_PINS_KEY,
  WATCH_CALENDAR_SECTION_EXCLUDE_KEY,
  WATCH_CALENDAR_SECTION_CHANNELS_KEY,
} from './companionTabs.ts'

const base = { can_update: true, values: {} }

assert.deepEqual(companionTabs([]).map((tab) => tab.label), [])
assert.equal(isBuiltinThemeTab('basic'), true)
assert.equal(isBuiltinThemeTab('c:kanjutheme:下载'), false)
assert.equal(companionSavePlan('basic', true), 'theme')
assert.equal(companionSavePlan('c:kanjutheme:下载', true), 'plugin')
assert.equal(companionSavePlan('c:kanjutheme:下载', false), 'readonly')

assert.equal(companionFieldsetBucket('apk_android_url'), 'download')
assert.equal(companionFieldsetBucket('short_drama_type_id'), 'shortDrama')
assert.equal(companionFieldsetBucket('midnight_type_id'), 'midnight')
assert.equal(companionFieldsetBucket('midnight_eth_type_ids'), 'midnight')
assert.equal(companionFieldsetBucket('midnight_eth_cover'), 'midnight')
assert.equal(companionFieldsetBucket('sec_movie_type_id'), 'home')
assert.equal(companionFieldsetBucket('ad_image_urls'), 'ads')
assert.equal(companionFieldsetBucket('ai_placeholder'), 'ai')
assert.equal(companionFieldsetBucket('ai_cases'), 'ai')
assert.equal(companionFieldsetBucket('hero_suggest_chips'), 'ai')
assert.equal(companionFieldsetBucket('cal_pins'), 'watchCalendar')
assert.equal(companionFieldsetBucket('cal_channels'), 'watchCalendar')
assert.equal(companionFieldsetBucket('mystery'), 'other')

const one = companionTabs([
  {
    ...base,
    slug: 'kanjutheme',
    name: 'Kanju',
    schema: [
      { key: 'a', type: 'url', label: 'Android', group: '下载' },
      { key: 'b', type: 'type_id', label: '短剧', group: '栏目' },
    ],
  },
])
assert.deepEqual(one.map((t) => t.label), ['下载', '栏目'])

const two = companionTabs([
  {
    ...base,
    slug: 'kanjutheme',
    name: 'Kanju',
    schema: [{ key: 'a', type: 'string', label: 'A', group: '广告' }],
  },
  {
    ...base,
    slug: 'other',
    name: 'Other',
    schema: [{ key: 'b', type: 'string', label: 'B', group: '广告' }],
  },
])
assert.deepEqual(two.map((t) => t.label), ['Kanju · 广告', 'Other · 广告'])

const blocks = companionBlocks([
  { key: 'apk_android_url', type: 'url', label: 'Android' },
  { key: 'title', type: 'string', label: '标题', pair: 'sec' },
  { key: 'sub', type: 'string', label: '副标题', pair: 'sec' },
  { key: 'type', type: 'type_id', label: '分类' },
  { key: 'ads', type: 'media_rows', label: '广告' },
  { key: 'cal_pins', type: 'string_list', label: '强制置顶（钉日）' },
  { key: 'cal_exclude_vod_ids', type: 'string_list', label: '永不进周历的影片 ID' },
  { key: 'note', type: 'future_widget', label: '备注' },
])
assert.deepEqual(
  blocks.map((block) => block.id),
  ['fieldset:download', 'fieldset:watchCalendar', 'fieldset:other'],
)
assert.equal(blocks[0].legendKey, COMPANION_SECTION_DOWNLOAD)
assert.equal(blocks[1].kind, 'fieldset')
assert.equal(blocks[1].legendKey, WATCH_CALENDAR_FIELDSET_LEGEND_KEY)
assert.ok(blocks[1].sections)
assert.deepEqual(
  blocks[1].sections.map((s) => s.id),
  ['pins', 'exclude'],
)
assert.equal(blocks[1].sections[0].legendKey, WATCH_CALENDAR_SECTION_PINS_KEY)
assert.equal(blocks[1].sections[1].legendKey, WATCH_CALENDAR_SECTION_EXCLUDE_KEY)
// pair + type + media_rows + note → other（无 kanju 前缀规则）
const other = blocks[2]
assert.equal(other.id, 'fieldset:other')
assert.deepEqual(
  other.blocks.map((b) => b.kind),
  ['pair', 'type_id', 'media_rows', 'text'],
)

// 日历字段无 group → 仍合进主配套 tab；整页 fieldset 分区
const cal = companionTabs([
  {
    ...base,
    slug: 'kanjutheme',
    name: 'Kanju',
    schema: [
      { key: 'apk_android_url', type: 'url', label: 'Android APK URL' },
      { key: 'apk_ios_url', type: 'url', label: 'iOS' },
      { key: 'short_drama_type_id', type: 'type_id', label: '短剧' },
      { key: 'midnight_type_id', type: 'type_id', label: '午夜', multiple: true },
      { key: 'sec_movie_type_id', type: 'type_id', label: '电影分区' },
      { key: 'ai_placeholder', type: 'string', label: 'AI 占位' },
      { key: 'hero_suggest_chips', type: 'string_list', label: '推荐词' },
      { key: 'cal_auto_enabled', type: 'bool', label: '是否按规则自动往周历填片' },
      { key: 'cal_source_type_ids', type: 'type_id', label: '自动取片分类', multiple: true },
      { key: 'cal_exclude_type_ids', type: 'type_id', label: '排除分类', multiple: true },
      { key: 'cal_max_per_day', type: 'int', label: '每天最多自动放入几部' },
      { key: 'cal_pins', type: 'string_list', label: '强制置顶（钉日）' },
      { key: 'cal_exclude_vod_ids', type: 'string_list', label: '永不进周历的影片 ID' },
      { key: 'cal_channels', type: 'string_list', label: '追剧频道列' },
    ],
  },
])
assert.deepEqual(cal.map((t) => t.label), ['Kanju'])
assert.equal(cal[0].id, 'c:kanjutheme:Kanju')
assert.equal(cal.length, 1)

const calBlocks = companionBlocks(cal[0].fields)
assert.deepEqual(
  calBlocks.map((b) => b.id),
  [
    'fieldset:download',
    'fieldset:shortDrama',
    'fieldset:midnight',
    'fieldset:home',
    'fieldset:ai',
    'fieldset:watchCalendar',
  ],
)
assert.equal(calBlocks[0].legendKey, COMPANION_SECTION_DOWNLOAD)
assert.equal(calBlocks[1].legendKey, COMPANION_SECTION_SHORT_DRAMA)
assert.equal(calBlocks[2].legendKey, COMPANION_SECTION_MIDNIGHT)
assert.equal(calBlocks[3].legendKey, COMPANION_SECTION_HOME)
assert.deepEqual(
  calBlocks[3].blocks.map((b) => b.kind),
  ['type_id'],
)
assert.equal(calBlocks[4].legendKey, COMPANION_SECTION_AI)
assert.equal(calBlocks[5].legendKey, WATCH_CALENDAR_FIELDSET_LEGEND_KEY)
assert.ok(calBlocks[5].sections)
assert.deepEqual(
  calBlocks[5].sections.map((s) => s.id),
  ['auto', 'channels', 'pins', 'exclude'],
)
assert.equal(calBlocks[5].sections[0].legendKey, WATCH_CALENDAR_SECTION_AUTO_KEY)
assert.deepEqual(
  calBlocks[5].sections[0].blocks.map((b) => b.kind),
  ['bool', 'type_id', 'type_id', 'int'],
)
assert.equal(calBlocks[5].sections[1].id, 'channels')
assert.equal(calBlocks[5].sections[1].legendKey, WATCH_CALENDAR_SECTION_CHANNELS_KEY)
assert.deepEqual(
  calBlocks[5].sections[1].blocks.map((b) => b.kind),
  ['cal_channels'],
)
assert.equal(calBlocks[5].sections[1].blocks[0].field.key, 'cal_channels')
// 无 ad_* 字段时不出现配套「广告」fieldset（广告统一走主题「广告设置」）
assert.ok(!calBlocks.some((b) => b.id === 'fieldset:ads'))
assert.equal(companionFieldsetBucket('ad_image_urls'), 'ads') // 规则保留，仅无字段

console.log('companionTabs ok')
