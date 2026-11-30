import { defineComponent } from 'vue';

/** @deprecated 壳内 footer 已改用 layout/index.vue 的 .mac-footer */
export default defineComponent({
  name: 'PageFooter',
  setup() {
    return () => null;
  },
});
