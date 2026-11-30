import assert from 'node:assert/strict'
import { apiToUi, uiColorsToApi, uiToStepPayload } from './mapThemeDesignDraft.ts'

const cfg = {
  attributes: {
    preset_id: 'preset-sidebar',
    color_scheme: 'indigo',
    colors: { accent: '#112233', bg: '#ffffff', text: '#000000' },
    font_family: 'Inter, system-ui, sans-serif',
    font_size: 18,
    logo: '/logo.png',
  },
  navbar: { type_ids: [1, 2] },
  footer: { links: [{ text: '首页', url: '/' }] },
}

const ui = apiToUi(cfg, 'default', 1)
assert.equal(ui.theme, 'default')
assert.equal(ui.preset_id, 'preset-sidebar')
assert.equal(ui.color_scheme, 'indigo')
assert.equal(ui.colors?.primary, '#112233')
assert.deepEqual(ui.nav_type_ids, ['1', '2'])

const back = uiColorsToApi({ primary: '#abcdef', bg: '#111111', text: '#222222' }, cfg.attributes.colors)
assert.equal(back.accent, '#abcdef')

const payload = uiToStepPayload(2, { ...ui, font_size: 20, colors: { primary: '#abcdef' } }, cfg)
assert.equal(payload?.step, 'attributes')
assert.equal(payload?.data.font_size, 20)

const presetPayload = uiToStepPayload(0, { ...ui, preset_id: 'preset-np2' }, cfg)
assert.equal(presetPayload?.step, 'preset')
assert.equal(presetPayload?.data.preset_id, 'preset-np2')

console.log('mapThemeDesignDraft.test.mjs: ok')
