<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs ref="aiEnhanceRoot" v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.topic.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="topic-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <div
                  data-testid="topic-status"
                  :data-option-labels="TOPIC_STATUS_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.topic_status"
                    :options="TOPIC_STATUS_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.topic.info.recommend')">
                <div
                  data-testid="topic-level"
                  :data-option-labels="TOPIC_LEVEL_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.topic_level"
                    :options="TOPIC_LEVEL_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item label=" ">
                <a-checkbox v-model:checked="uptimeChecked">{{ $t('views.topic.info.updateTime') }}</a-checkbox>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.color')">
                <a-input v-model:value="editModel.topic_color" placeholder="#000000" data-testid="topic-color" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.common.sort')">
                <a-input v-model:value="editModel.topic_sort" placeholder="0-65535" data-testid="topic-sort" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.template')" required>
                <a-input v-model:value="editModel.topic_tpl" data-testid="topic-tpl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.topic.info.kb65357')">
            <div class="mac-relation-field">
              <a-input
                v-model:value="editModel.topic_rel_vod"
                :placeholder="$t('views.topic.info.kc79baf')"
                data-testid="topic-rel-vod"
              />
              <ContentRelationPicker v-model:value="editModel.topic_rel_vod" module="vod" testid="topic-rel-vod" />
            </div>
          </a-form-item>

          <a-form-item :label="$t('views.topic.info.k9567ef')">
            <div class="mac-relation-field">
              <a-input
                v-model:value="editModel.topic_rel_art"
                :placeholder="$t('views.topic.info.ke2d920')"
                data-testid="topic-rel-art"
              />
              <ContentRelationPicker v-model:value="editModel.topic_rel_art" module="art" testid="topic-rel-art" />
            </div>
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.coverImage')">
                <MacImageUpload v-model="editModel.topic_pic" data-testid="topic-pic" thumb @thumb="(v: string) => (editModel.topic_pic_thumb = v)" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.k0f088d')">
                <MacImageUpload v-model="editModel.topic_pic_thumb" data-testid="topic-pic-thumb" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.k151d4f')">
                <MacImageUpload v-model="editModel.topic_pic_slide" data-testid="topic-pic-slide" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.topic_name" data-testid="topic-name" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.k72cf37')">
                <a-input v-model:value="editModel.topic_sub" data-testid="topic-sub" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.k6d20e5')">
                <a-input v-model:value="editModel.topic_en" data-testid="topic-en" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.topic.info.kd5ce47')">
                <a-input v-model:value="editModel.topic_letter" :maxlength="1" data-testid="topic-letter" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.common.remark')">
            <a-input v-model:value="editModel.topic_remarks" data-testid="topic-remarks" />
          </a-form-item>

          <!-- ：v10 `topic_type`「分类」自由文本（多个用逗号分隔），写入侧 `mid_scope`，同 v10 `topic/info.html:183-188` -->
          <a-form-item :label="$t('views.topic.info.k7f946f')">
            <a-input v-model:value="editModel.topic_type" :placeholder="$t('views.topic.info.kd41b8a')" data-testid="topic-type" />
          </a-form-item>

          <a-form-item label="TAG">
            <a-input v-model:value="editModel.topic_tag" :placeholder="$t('views.topic.info.kd41b8a')" data-testid="topic-tag" />
          </a-form-item>

          <a-form-item :label="$t('views.topic.info.seoTitle')">
            <a-input v-model:value="editModel.topic_title" data-testid="topic-seo-title" />
          </a-form-item>

          <a-form-item :label="$t('views.topic.info.seoKeyword')">
            <a-input v-model:value="editModel.topic_key" data-testid="topic-seo-key" />
          </a-form-item>

          <a-form-item :label="$t('views.topic.info.seoDesc')">
            <a-input v-model:value="editModel.topic_des" data-testid="topic-seo-des" />
          </a-form-item>

          <a-form-item :label="$t('views.topic.info.intro')">
            <a-textarea v-model:value="editModel.topic_blurb" :rows="2" data-testid="topic-blurb" />
          </a-form-item>

          <a-form-item :label="$t('views.common.detail')">
            <div data-testid="topic-content">
              <TopicContentEditor v-model="editModel.topic_content" />
            </div>
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="other" :tab="$t('views.topic.info.tabOther')">
        <a-descriptions bordered size="small" :column="3">
          <a-descriptions-item :label="$t('views.topic.info.kb797f4')">{{ editModel.topic_up }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.kb40c9c')">{{ editModel.topic_down }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.k3d0a29')">{{ editModel.topic_hits }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.kdbd899')">{{ editModel.topic_hits_month }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.k19f34e')">{{ editModel.topic_hits_week }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.kfe1b14')">{{ editModel.topic_hits_day }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.k108db1')">{{ editModel.topic_score }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.kaf64c9')">{{ editModel.topic_score_all }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.topic.info.kadf333')">{{ editModel.topic_score_num }}</a-descriptions-item>
        </a-descriptions>
      </a-tab-pane>

      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="topic" :source="i18nSource" test-id-prefix="topic" />
      </a-tab-pane>
    </a-tabs>

    <div class="mac-topic-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.topic.info.backList') }}</a-button>
        <a-button type="primary" data-testid="topic-save-btn" :loading="saving" @click="submit">
          {{ $t('views.common.save') }}
        </a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import ContentRelationPicker from '@/components/contentRelation/ContentRelationPicker.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    TOPIC_LEVEL_OPTIONS,
    TOPIC_STATUS_OPTIONS,
    fetchTopicInfo,
    saveTopic,
  } from '@/api/topic'
  import {
    applyTopicInfo,
    emptyTopicModel,
    topicRouteBase,
    type TopicEditModel,
  } from '../topicForm'
  import TopicContentEditor from '../TopicContentEditor.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { useAiEnhance } from '@/composables/useAiEnhance'

  const { t } = useI18n()

  defineOptions({ name: 'TopicInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const activeTab = ref('base')
  const uptimeChecked = ref(true)
  const editModel = reactive<TopicEditModel>(emptyTopicModel())

  // ：普通文本字段后的「✨ AI」润色按钮（照 v10 插件 aicontent 的编辑页注入）
  const aiEnhanceRoot = ref<{ $el?: HTMLElement } | null>(null)
  useAiEnhance({
    root: () => aiEnhanceRoot.value?.$el,
    model: editModel as unknown as Record<string, unknown>,
    prefix: 'topic',
    contentType: 'topic',
    titleKey: 'topic_name',
    keyMap: { 'topic-seo-title': 'topic_title', 'topic-seo-key': 'topic_key', 'topic-seo-des': 'topic_des' },
  })
  // ：多语言页签；保存只提交与加载时不同的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.topic_name,
    sub: editModel.topic_sub,
    remarks: editModel.topic_remarks,
    type: editModel.topic_type,
    tag: editModel.topic_tag,
    blurb: editModel.topic_blurb,
    content: editModel.topic_content,
    seo_title: editModel.topic_title,
    seo_key: editModel.topic_key,
    seo_des: editModel.topic_des,
  }))

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  const pageTitle = computed(() => (isEdit.value ? t('views.topic.info.editTopic') : t('views.topic.info.addTopic')))

  function goBack() {
    router.push(`${topicRouteBase(route.meta?.moduleKey)}/topic/data`)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      const data = await fetchTopicInfo(id > 0 ? id : undefined)
      applyTopicInfo(editModel, data.info || {})
      i18nOriginal = normalizeI18n('topic', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    if (!editModel.topic_name.trim()) {
      message.warning(t('views.topic.info.pleaseFillName'))
      return
    }
    if (!editModel.topic_tpl.trim()) {
      message.warning(t('views.topic.info.pleaseFillTemplate'))
      return
    }
    saving.value = true
    try {
      await saveTopic({
        ...editModel,
        uptime: uptimeChecked.value ? 1 : 0,
        i18n: changedI18n('topic', i18nOriginal, i18nModel.value),
      })
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)

  watch(
    () => route.query.id,
    () => {
      load()
    },
  )
</script>

<style lang="less" scoped>
  .mac-topic-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }
  /* ：关联字段输入框 + 「查询数据」按钮同一行 */
  .mac-relation-field {
    display: flex;
    gap: 8px;
  }
</style>
