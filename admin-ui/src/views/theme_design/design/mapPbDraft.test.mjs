import assert from 'node:assert/strict'
import {
  findChromeBlockInRegions,
  normalizePbSlots,
  pageBlocksFromDraft,
  pageRegionsFromDraft,
  uiBlocksToHomepagePayload,
  upsertChromeBlockInRegions,
} from './mapPbDraft.ts'

const draft = {
  pages: {
    'index/index': {
      blocks: [
        {
          id: 'filmstrip_layout_1',
          component: 'filmstrip_layout',
          label: 'filmstrip_layout',
          enabled: true,
          props: {},
          slots: {
            banner: [{ id: 'vod_carousel_1', component: 'vod_carousel', label: 'vod_carousel', enabled: true, props: {} }],
            feed: [{ id: 'vod_list_1', component: 'vod_list', label: 'vod_list', enabled: true, props: { card: 'poster-v', ratio: '16-9' } }],
          },
        },
        {
          id: 'columns_1',
          component: 'columns',
          label: 'columns',
          enabled: true,
          props: {},
          // malformed array slots (legacy)
          slots: [
            [{ id: 'section_l', component: 'section', label: 'section', enabled: true, props: { title: 'L' }, slots: { body: [{ id: 'vod_list_l', component: 'vod_list', label: 'vod_list', enabled: true, props: {} }] } }],
            [{ id: 'section_r', component: 'section', label: 'section', enabled: true, props: { title: 'R' }, slots: { body: [{ id: 'rank_list_r', component: 'rank_list', label: 'rank_list', enabled: true, props: {} }] } }],
          ],
        },
      ],
    },
  },
}

const blocks = pageBlocksFromDraft(draft, 'index/index')
assert.equal(blocks.length, 2)
assert.ok(blocks[0].slots?.feed?.[0])
assert.equal(blocks[0].slots.feed[0].component, 'vod_list')
assert.equal(blocks[0].slots.feed[0].props.card, 'poster-v')
assert.equal(blocks[1].slots?.['0']?.[0]?.component, 'section')
assert.equal(blocks[1].slots['0'][0].slots.body[0].component, 'vod_list')
assert.equal(blocks[1].slots['1'][0].slots.body[0].component, 'rank_list')

const payload = uiBlocksToHomepagePayload(blocks)
const content = payload.page.regions.content
assert.ok(content[0].slots.feed[0].props.card === 'poster-v')
assert.ok(content[1].slots['0'][0].slots.body[0].component === 'vod_list')

const norm = normalizePbSlots([[{ id: 'a', component: 'section', label: 's', enabled: true, props: {} }]])
assert.equal(norm['0'][0].component, 'section')


// chrome regions persist
const withChrome = upsertChromeBlockInRegions({}, 'site_nav', { logo: 'uploads/logo.png' })
assert.equal(withChrome.site_header[0].props.logo, 'uploads/logo.png')
const again = upsertChromeBlockInRegions(withChrome, 'site_nav', { logo: 'uploads/logo2.png', max: 6 })
assert.equal(again.site_header[0].props.logo, 'uploads/logo2.png')
assert.equal(again.site_header[0].props.max, 6)
assert.equal(findChromeBlockInRegions(again, 'site_nav').props.logo, 'uploads/logo2.png')

const draftChrome = {
  pages: {
    'index/index': {
      regions: {
        content: [],
        site_header: [{ id: 'site_nav_1', component: 'site_nav', label: 'nav', enabled: true, props: { logo: 'a.png' } }],
      },
    },
  },
}
const regions = pageRegionsFromDraft(draftChrome, 'index/index')
assert.equal(regions.site_header[0].props.logo, 'a.png')
const payload2 = uiBlocksToHomepagePayload([], regions)
assert.equal(payload2.page.regions.site_header[0].props.logo, 'a.png')
assert.ok(Array.isArray(payload2.page.regions.content))

console.log('mapPbDraft.test.mjs: ok')

