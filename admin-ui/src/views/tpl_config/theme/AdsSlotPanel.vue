<template>
  <!--
    广告位的投放方式面板：运营默认看到「上传图片 + 跳转链接」，需要贴联盟代码时切到「广告代码」。
    两种方式写同一组配置（`content` / `pic` / `pic_mobile` / `link`），后端渲染时以 `content` 是否为空决定用哪个，
    所以切换只影响表单显示，不清空另一块已存值，老数据也不会被改写。
    ：图片位拆 PC / 移动端双上传，缺一端时前台互为回退。
  -->
  <div class="mac-ad-slot" :data-testid="`tpl-ad-slot-${slot}`">
    <div class="mac-ad-slot__head">
      <span class="mac-ad-slot__title">{{ title }}</span>
      <a-switch
        :checked="enabled === '1'"
        :data-testid="`tpl-ads-${slot}-btn`"
        @update:checked="(v: boolean) => emit('update', `ads.${slot}.btn`, v ? '1' : '0')"
      />
    </div>

    <a-radio-group
      :value="mode"
      size="small"
      :disabled="disabled"
      class="mac-ad-slot__mode"
      :data-testid="`tpl-ads-${slot}-mode`"
      @update:value="(v) => setMode(String(v))"
    >
      <a-radio-button :value="AD_MODE_IMAGE">{{ K('adModeImage') }}</a-radio-button>
      <a-radio-button :value="AD_MODE_CODE">{{ K('adModeCode') }}</a-radio-button>
    </a-radio-group>

    <!-- 对联宽高作用于容器，图片/代码模式都要配，不再单独 fieldset -->
    <div v-if="sides === 'left-right'" class="mac-ad-slot__size" :data-testid="`tpl-ads-${slot}-size`">
      <a-input
        :value="sizeW"
        :disabled="disabled"
        :placeholder="K('adWidth')"
        :data-testid="`tpl-ads-${slot}-w`"
        @update:value="(v: string) => emit('update', `ads.${slot}.w`, v)"
      >
        <template #addonBefore>{{ K('adWidth') }}</template>
      </a-input>
      <a-input
        :value="sizeH"
        :disabled="disabled"
        :placeholder="K('adHeight')"
        :data-testid="`tpl-ads-${slot}-h`"
        @update:value="(v: string) => emit('update', `ads.${slot}.h`, v)"
      >
        <template #addonBefore>{{ K('adHeight') }}</template>
      </a-input>
      <p class="mac-ad-slot__tip">{{ K('adSizeTip') }}</p>
    </div>

    <div v-if="mode === AD_MODE_IMAGE" class="mac-ad-slot__body" :data-testid="`tpl-ads-${slot}-image`">
      <template v-if="sides === 'left-right'">
        <div
          v-for="side in (['left', 'right'] as const)"
          :key="side"
          class="mac-ad-slot__side"
          :data-testid="`tpl-ads-${slot}-${side}`"
        >
          <span class="mac-ad-slot__side-label">
            {{ sideLabels ? sideLabels[side] : K(side === 'left' ? 'adDoubleLeft' : 'adDoubleRight') }}
          </span>
          <div class="mac-ad-slot__pics">
            <div class="mac-ad-slot__pic">
              <span class="mac-ad-slot__pic-label">{{ K('adPicPc') }}</span>
              <MacImageUpload
                :model-value="sidePic(side)"
                upload-type="image"
                :disabled="disabled"
                @update:model-value="(v: string) => emit('update', `ads.${slot}.pic_${side}`, v)"
              />
            </div>
            <div class="mac-ad-slot__pic">
              <span class="mac-ad-slot__pic-label">{{ K('adPicMobile') }}</span>
              <MacImageUpload
                :model-value="sidePicMobile(side)"
                upload-type="image"
                :disabled="disabled"
                @update:model-value="(v: string) => emit('update', `ads.${slot}.pic_${side}_mobile`, v)"
              />
            </div>
          </div>
          <a-input
            :value="sideLink(side)"
            :disabled="disabled"
            placeholder="https://"
            :data-testid="`tpl-ads-${slot}-${side}-link`"
            @update:value="(v: string) => emit('update', `ads.${slot}.link_${side}`, v)"
          >
            <template #addonBefore>{{ K('adLink') }}</template>
          </a-input>
        </div>
      </template>

      <template v-else>
        <div class="mac-ad-slot__pics">
          <div class="mac-ad-slot__pic">
            <span class="mac-ad-slot__pic-label">{{ K('adPicPc') }}</span>
            <MacImageUpload
              :model-value="pic"
              upload-type="image"
              :disabled="disabled"
              @update:model-value="(v: string) => emit('update', `ads.${slot}.pic`, v)"
            />
          </div>
          <div class="mac-ad-slot__pic">
            <span class="mac-ad-slot__pic-label">{{ K('adPicMobile') }}</span>
            <MacImageUpload
              :model-value="picMobile"
              upload-type="image"
              :disabled="disabled"
              @update:model-value="(v: string) => emit('update', `ads.${slot}.pic_mobile`, v)"
            />
          </div>
        </div>
        <a-input
          :value="link"
          :disabled="disabled"
          class="mac-ad-slot__link"
          placeholder="https://"
          :data-testid="`tpl-ads-${slot}-link`"
          @update:value="(v: string) => emit('update', `ads.${slot}.link`, v)"
        >
          <template #addonBefore>{{ K('adLink') }}</template>
        </a-input>
      </template>
    </div>

    <div v-else class="mac-ad-slot__body">
      <a-textarea
        :value="content"
        :rows="4"
        :disabled="disabled"
        :data-testid="`tpl-ads-${slot}-content`"
        :placeholder="K('adCodePlaceholder')"
        @update:value="(v: string) => emit('update', `ads.${slot}.content`, v)"
      />
      <p class="mac-ad-slot__tip">{{ K('adCodeOrPicTip') }}</p>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { AD_MODE_CODE, AD_MODE_IMAGE, inferAdMode } from './adMode'

  defineOptions({ name: 'AdsSlotPanel' })

  const props = defineProps<{
    slot: string
    title: string
    config: Record<string, unknown>
    disabled?: boolean
    /** `left-right`：左右各一对 PC/移动图（全站对联、首页搜索框两侧图）。 */
    sides?: 'left-right'
    /** 左右两侧的标题文案；不传时用「左侧图片 / 右侧图片」。 */
    sideLabels?: { left: string; right: string }
  }>()

  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const { t } = useI18n()
  const K = (key: string) => t(`views.tpl_config.theme.v10Ads.${key}`)

  const group = computed(() => (props.config[props.slot] ?? {}) as Record<string, unknown>)
  const enabled = computed(() => (group.value.btn === true || group.value.btn === '1' ? '1' : '0'))
  const pic = computed(() => String(group.value.pic ?? ''))
  const picMobile = computed(() => String(group.value.pic_mobile ?? ''))
  const link = computed(() => String(group.value.link ?? ''))
  const content = computed(() => String(group.value.content ?? ''))
  const sizeW = computed(() => String(group.value.w ?? ''))
  const sizeH = computed(() => String(group.value.h ?? ''))

  function sidePic(side: 'left' | 'right'): string {
    return String(group.value[`pic_${side}`] ?? '')
  }

  function sidePicMobile(side: 'left' | 'right'): string {
    return String(group.value[`pic_${side}_mobile`] ?? '')
  }

  function sideLink(side: 'left' | 'right'): string {
    return String(group.value[`link_${side}`] ?? '') || link.value
  }

  const manualMode = ref<string | null>(null)
  const mode = computed(() => manualMode.value ?? inferAdMode(group.value))

  function setMode(next: string) {
    manualMode.value = next
  }
</script>

<style lang="less" scoped>
  .mac-ad-slot {
    padding: 12px 14px;
    margin-bottom: 12px;
    background: #fff;
    border: 1px solid #f0f0f0;
    border-radius: 6px;
  }

  .mac-ad-slot__head {
    display: flex;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
  }

  .mac-ad-slot__title {
    font-weight: 600;
  }

  .mac-ad-slot__mode {
    margin: 10px 0;
  }

  .mac-ad-slot__size {
    display: grid;
    grid-template-columns: minmax(140px, 220px) minmax(140px, 220px);
    gap: 10px 12px;
    align-items: start;
    margin-bottom: 10px;
  }

  .mac-ad-slot__size .mac-ad-slot__tip {
    grid-column: 1 / -1;
  }

  .mac-ad-slot__body {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .mac-ad-slot__link {
    max-width: 520px;
  }

  .mac-ad-slot__pics {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
  }

  .mac-ad-slot__pic {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .mac-ad-slot__pic-label {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-ad-slot__side {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 10px;
    background: #fafafa;
    border-radius: 6px;
  }

  .mac-ad-slot__side-label {
    font-size: 13px;
    font-weight: 600;
    color: rgba(0, 0, 0, 0.65);
  }

  .mac-ad-slot__tip {
    margin: 0;
    color: rgba(0, 0, 0, 0.45);
  }
</style>
