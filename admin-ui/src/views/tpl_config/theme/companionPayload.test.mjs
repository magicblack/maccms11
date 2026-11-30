import assert from 'node:assert/strict'
import { buildCompanionPayload, companionIntValue, companionTypeIdText } from './companionPayload.ts'

const baseState = {
  text: { cal_max_per_day: '24' },
  typeText: { short_drama_type_id: '53' },
  lists: { hero_suggest_chips: ['AI漫剧'] },
  rows: {},
  flags: { cal_auto_enabled: true },
}

const fields = [
  { key: 'cal_max_per_day', type: 'int', label: 'max', min: 0, max: 500 },
  { key: 'short_drama_type_id', type: 'type_id', label: '短剧', mid: 1 },
  { key: 'midnight_type_id', type: 'type_id', label: '午夜', mid: 1, multiple: true },
  { key: 'cal_auto_enabled', type: 'bool', label: 'auto' },
  { key: 'hero_suggest_chips', type: 'string_list', label: 'chips' },
  { key: 'apk_android_url', type: 'url', label: 'apk' },
]

assert.equal(companionIntValue('24', fields[0]), 24)
assert.equal(companionIntValue('', fields[0]), 0)
assert.equal(companionIntValue('999', fields[0]), 500)
// 审核补：小数取整、非数字退回 min、低于 min 钳到 min
assert.equal(companionIntValue('2.7', fields[0]), 2)
assert.equal(companionIntValue('abc', fields[0]), 0)
assert.equal(companionIntValue('-5', fields[0]), 0)
assert.equal(companionIntValue('7', { key: 'k', type: 'int', label: 'k', min: 1, max: null }), 7)
assert.equal(companionIntValue('', { key: 'k', type: 'int', label: 'k', min: 1, max: null }), 1)

assert.equal(companionTypeIdText(53, false), '53')
assert.equal(companionTypeIdText(0, false), '')
assert.equal(companionTypeIdText('65,113', true), '65,113')
assert.equal(companionTypeIdText([65, 113, 114], true), '65,113,114')
assert.equal(companionTypeIdText('65, 113', true), '65,113')

const body = buildCompanionPayload(fields, {
  ...baseState,
  typeText: { ...baseState.typeText, midnight_type_id: '65,113' },
  text: { ...baseState.text, apk_android_url: 'https://x/apk' },
})

assert.equal(typeof body.cal_max_per_day, 'number')
assert.equal(body.cal_max_per_day, 24)
assert.equal(body.short_drama_type_id, 53)
assert.equal(body.midnight_type_id, '65,113')
assert.equal(body.cal_auto_enabled, true)
assert.deepEqual(body.hero_suggest_chips, ['AI漫剧'])
assert.equal(body.apk_android_url, 'https://x/apk')

console.log('companionPayload ok')
