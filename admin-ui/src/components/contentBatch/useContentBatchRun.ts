import { ref } from 'vue'
import { Modal } from 'ant-design-vue'
import { contentBatchDryRun, type ContentBatchResource, type ContentBatchTask } from '@/api/contentBatch'
import { useI18n } from '@/hooks/useI18n'

/** 批量页共用：任务进度 + 彻底删除前用 dry_run 取命中数二次确认。 */
export function useContentBatchRun(res: ContentBatchResource) {
  const { t } = useI18n()
  const task = ref<ContentBatchTask | null>(null)

  function onProgress(next: ContentBatchTask) {
    task.value = next
  }

  async function confirmPurge(body: Record<string, unknown>): Promise<boolean> {
    const matched = await contentBatchDryRun(res, body)
    return new Promise((resolve) => {
      Modal.confirm({
        title: t('components.contentBatch.confirmPurge', { n: matched }),
        okType: 'danger',
        onOk: () => resolve(true),
        onCancel: () => resolve(false),
      })
    })
  }

  return { task, onProgress, confirmPurge }
}
