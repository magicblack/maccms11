import assert from 'node:assert/strict'
import { drawerSchemaFields } from './drawerSchema.ts'

const fields = [
  { key: 'ok', type: 'string' },
  { key: 'ads', type: 'media_rows' },
  { key: 'title', type: 'string', pair: 'sec' },
  { key: 'sub', type: 'string', pair: 'sec' },
]
assert.deepEqual(
  drawerSchemaFields(fields).map((field) => field.key),
  ['ok'],
)
console.log('drawerSchema ok')
