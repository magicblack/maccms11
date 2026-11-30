import { nextTick, unref } from 'vue';
import type { Ref } from 'vue';
import type { Options } from 'sortablejs';

export function useSortable(el: HTMLElement | Ref<HTMLElement | null>, options?: Options) {
  function initSortable() {
    nextTick(async () => {
      const target = unref(el);
      if (!target) return;

      const Sortable = (await import('sortablejs')).default;
      Sortable.create(target, {
        animation: 500,
        delay: 400,
        delayOnTouchOnly: true,
        ...options,
      });
    });
  }

  return { initSortable };
}
