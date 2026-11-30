<template>
  <div class="mac-publish-groups" data-testid="publish-groups-editor">
    <div v-for="(group, gIdx) in groups" :key="gIdx" class="mac-publish-groups__card">
      <div class="mac-publish-groups__card-head">
        <span class="mac-publish-groups__card-title">{{ $t('components.configFields.domainGroup', { n: gIdx + 1 }) }}</span>
        <a-button size="small" danger :data-testid="`publish-group-remove-${gIdx}`" @click="removeGroup(gIdx)">{{ $t('components.configFields.deleteGroup') }}</a-button>
      </div>
      <div class="mac-publish-groups__meta">
        <a-form-item :label="$t('components.configFields.groupId')">
          <a-input
            class="mac-sys-form__control"
            :value="group.id"
            placeholder="group1"
            :data-testid="`publish-group-id-${gIdx}`"
            @update:value="(v: string) => patchGroup(gIdx, 'id', v)"
          />
          <div class="mac-sys-form__tip">{{ $t('components.configFields.groupIdPathHint') }}</div>
        </a-form-item>
        <a-form-item :label="$t('components.configFields.groupTitle')">
          <a-input
            class="mac-sys-form__control"
            :value="group.title"
            :placeholder="$t('components.configFields.groupTitlePlaceholder')"
            :data-testid="`publish-group-title-${gIdx}`"
            @update:value="(v: string) => patchGroup(gIdx, 'title', v)"
          />
        </a-form-item>
        <a-form-item :label="$t('components.configFields.groupHint')">
          <a-input
            class="mac-sys-form__control"
            :value="group.hint"
            :placeholder="$t('components.configFields.hintOptional')"
            :data-testid="`publish-group-hint-${gIdx}`"
            @update:value="(v: string) => patchGroup(gIdx, 'hint', v)"
          />
        </a-form-item>
      </div>
      <p class="mac-publish-groups__urls-label">{{ $t('components.configFields.linkList') }}</p>
      <div class="mac-publish-groups__urls">
        <div v-for="(url, uIdx) in group.urls" :key="uIdx" class="mac-publish-groups__url-row">
          <a-input
            class="mac-sys-form__control"
            :value="url"
            placeholder="https://example.com"
            :data-testid="`publish-group-url-${gIdx}-${uIdx}`"
            @update:value="(v: string) => patchUrl(gIdx, uIdx, v)"
          />
          <a-button size="small" danger @click="removeUrl(gIdx, uIdx)">{{ $t('components.configFields.delete') }}</a-button>
        </div>
      </div>
      <a-button size="small" class="mac-publish-groups__add-url" :data-testid="`publish-group-addurl-${gIdx}`" @click="addUrl(gIdx)">{{ $t('components.configFields.addLink') }}</a-button>
    </div>
    <a-button type="dashed" block data-testid="publish-group-add" @click="addGroup">{{ $t('components.configFields.addDomainGroup') }}</a-button>
    <p v-if="tip" class="mac-sys-form__tip">{{ t(tip) }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import { message } from 'ant-design-vue'
  import {
    PUBLISH_GROUP_MAX,
    PUBLISH_URL_MAX,
    createEmptyPublishGroup,
    type PublishGroup,
  } from '@/utils/publishGroups'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  const props = defineProps<{
    configKey: string
    config: Record<string, unknown>
    tip?: string
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const groups = computed(() => (get(props.config, props.configKey) as PublishGroup[]) || [])

  function emitGroups(next: PublishGroup[]) {
    emit('update', props.configKey, next)
  }

  function patchGroup(idx: number, key: keyof PublishGroup, value: string) {
    const next = groups.value.map((g, i) => (i === idx ? { ...g, [key]: value } : g))
    emitGroups(next)
  }

  function patchUrl(gIdx: number, uIdx: number, value: string) {
    const next = groups.value.map((g, i) => {
      if (i !== gIdx) return g
      const urls = g.urls.map((u, j) => (j === uIdx ? value : u))
      return { ...g, urls }
    })
    emitGroups(next)
  }

  function addGroup() {
    if (groups.value.length >= PUBLISH_GROUP_MAX) {
      message.warning(t('components.configFields.maxGroups', { max: PUBLISH_GROUP_MAX }))
      return
    }
    emitGroups([...groups.value, createEmptyPublishGroup(groups.value.length)])
  }

  function removeGroup(idx: number) {
    emitGroups(groups.value.filter((_, i) => i !== idx))
  }

  function addUrl(gIdx: number) {
    const group = groups.value[gIdx]
    if (!group) return
    if (group.urls.length >= PUBLISH_URL_MAX) {
      message.warning(t('components.configFields.maxLinksPerGroup', { max: PUBLISH_URL_MAX }))
      return
    }
    const next = groups.value.map((g, i) => (i === gIdx ? { ...g, urls: [...g.urls, ''] } : g))
    emitGroups(next)
  }

  function removeUrl(gIdx: number, uIdx: number) {
    const next = groups.value.map((g, i) => {
      if (i !== gIdx) return g
      const urls = g.urls.filter((_, j) => j !== uIdx)
      return { ...g, urls: urls.length ? urls : [''] }
    })
    emitGroups(next)
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-publish-groups__card {
    margin-bottom: 12px;
    padding: 14px 16px;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 8px;
    background: #fff;
  }

  .mac-publish-groups__card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-publish-groups__card-title {
    font-size: 14px;
    font-weight: 600;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-publish-groups__meta {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0 16px;
  }

  .mac-publish-groups__urls-label {
    margin: 8px 0 10px;
    font-size: 13px;
    font-weight: 500;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-publish-groups__urls {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 12px;
  }

  .mac-publish-groups__url-row {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .mac-publish-groups__add-url {
    margin-top: 10px;
  }

  @media (max-width: 992px) {
    .mac-publish-groups__meta {
      grid-template-columns: 1fr;
    }

    .mac-publish-groups__urls {
      grid-template-columns: 1fr;
    }
  }
</style>
