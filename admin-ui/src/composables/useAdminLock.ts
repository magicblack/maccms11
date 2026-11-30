/**
 * 后台锁屏状态。存 localStorage，同一标签页内所有组件共享
 * 同一个 ref，其它标签页通过 storage 事件同步。
 */
import { ref, watch } from 'vue'

const KEY = 'mac-admin-locked'
const locked = ref(localStorage.getItem(KEY) === '1')

watch(locked, (value) => {
  if (value) localStorage.setItem(KEY, '1')
  else localStorage.removeItem(KEY)
})

window.addEventListener('storage', (e) => {
  if (e.key === KEY) locked.value = e.newValue === '1'
})

export function useAdminLock() {
  return {
    locked,
    lock: () => {
      locked.value = true
    },
    unlock: () => {
      locked.value = false
    },
  }
}
