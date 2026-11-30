<template>
  <a-modal
    :open="open"
    :title="title"
    :ok-text="okText"
    :cancel-text="cancelText || $t('views.common.cancel')"
    :confirm-loading="confirmLoading"
    :width="560"
    destroy-on-close
    class="mac-text-import-modal"
    @update:open="emit('update:open', $event)"
    @ok="emit('ok')"
  >
    <div v-if="showTemplate" class="mac-text-import__toolbar">
      <a-button type="link" size="small" class="mac-text-import__template-btn" @click="emit('download-template')">
        <template #icon><DownloadOutlined /></template>
        {{ $t('components.configFields.downloadTemplate') }}
      </a-button>
    </div>

    <a-upload-dragger
      class="mac-text-import__dragger"
      :show-upload-list="false"
      :accept="accept"
      :before-upload="onBeforeUpload"
    >
      <p class="mac-text-import__drag-title">{{ dragHint || $t('components.configFields.importDragHint') }}</p>
      <p class="mac-text-import__drag-sub">{{ $t('components.configFields.importDragSub') }}</p>
    </a-upload-dragger>

    <div class="mac-text-import__divider">
      <span>{{ $t('components.configFields.importOrPaste') }}</span>
    </div>

    <a-textarea
      :value="text"
      class="mac-text-import__text"
      :rows="rows"
      :placeholder="pastePlaceholder || $t('components.configFields.importPastePlaceholder')"
      :data-testid="testId"
      @update:value="emit('update:text', $event)"
    />
  </a-modal>
</template>

<script lang="ts" setup>
  import { DownloadOutlined } from '@ant-design/icons-vue'

  defineOptions({ name: 'MacTextImportModal' })

  withDefaults(
    defineProps<{
      open: boolean
      title: string
      text: string
      okText?: string
      cancelText?: string
      confirmLoading?: boolean
      accept?: string
      dragHint?: string
      pastePlaceholder?: string
      rows?: number
      testId?: string
      showTemplate?: boolean
    }>(),
    {
      accept: '.txt,.json',
      rows: 8,
      showTemplate: true,
    },
  )

  const emit = defineEmits<{
    'update:open': [value: boolean]
    'update:text': [value: string]
    ok: []
    'download-template': []
  }>()

  function onBeforeUpload(file: File) {
    const reader = new FileReader()
    reader.onload = () => {
      emit('update:text', String(reader.result || ''))
    }
    reader.readAsText(file)
    return false
  }
</script>

<style lang="less" scoped>
  .mac-text-import__toolbar {
    display: flex;
    justify-content: flex-end;
    margin: -4px 0 8px;
  }

  .mac-text-import__template-btn {
    padding-right: 0;
  }

  .mac-text-import__dragger {
    :deep(.ant-upload-drag) {
      border-radius: 8px;
      background: #fafafa;
      border-color: #d9d9d9;
    }

    :deep(.ant-upload-drag-container) {
      padding: 12px 16px;
    }
  }

  .mac-text-import__drag-title {
    margin: 0;
    font-size: 14px;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-text-import__drag-sub {
    margin: 4px 0 0;
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-text-import__divider {
    display: flex;
    align-items: center;
    margin: 14px 0 10px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;

    &::before,
    &::after {
      content: '';
      flex: 1;
      height: 1px;
      background: #f0f0f0;
    }

    span {
      padding: 0 12px;
    }
  }

  .mac-text-import__text {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', monospace;
    font-size: 12px;
  }
</style>
