<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs ref="aiEnhanceRoot" v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.art.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="art-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.category')" required>
                <a-select
                  v-model:value="editModel.type_id"
                  allow-clear
                  :placeholder="$t('views.art.info.selectCategory')"
                  :options="typeOptions"
                  data-testid="art-type"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.recommend')">
                <div
                  data-testid="art-level"
                  :data-option-labels="ART_LEVEL_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.art_level"
                    :options="ART_LEVEL_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <div
                  data-testid="art-status"
                  :data-option-labels="ART_STATUS_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.art_status"
                    :options="ART_STATUS_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.lock')">
                <div
                  data-testid="art-lock"
                  :data-option-labels="ART_LOCK_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.art_lock"
                    :options="ART_LOCK_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.color')">
                <a-input v-model:value="editModel.art_color" placeholder="#000000" data-testid="art-color" />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item label=" ">
                <a-checkbox v-model:checked="uptimeChecked">{{ $t('views.art.info.updateTime') }}</a-checkbox>
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.art.info.kb65357')">
            <div class="mac-relation-field">
              <a-input
                v-model:value="editModel.art_rel_vod"
                :placeholder="$t('views.art.info.k496437')"
                data-testid="art-rel-vod"
              />
              <ContentRelationPicker v-model:value="editModel.art_rel_vod" module="vod" testid="art-rel-vod" />
            </div>
          </a-form-item>

          <a-form-item :label="$t('views.art.info.k9567ef')">
            <div class="mac-relation-field">
              <a-input
                v-model:value="editModel.art_rel_art"
                :placeholder="$t('views.art.info.kfa4c0c')"
                data-testid="art-rel-art"
              />
              <ContentRelationPicker v-model:value="editModel.art_rel_art" module="art" testid="art-rel-art" />
            </div>
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.coverImage')">
                <MacImageUpload v-model="editModel.art_pic" data-testid="art-pic" thumb @thumb="(v: string) => (editModel.art_pic_thumb = v)" />
                <a-button size="small" :loading="aiSeoLoading" @click="generateSeo">AI SEO</a-button>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k0f088d')">
                <MacImageUpload v-model="editModel.art_pic_thumb" data-testid="art-pic-thumb" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k151d4f')">
                <MacImageUpload v-model="editModel.art_pic_slide" data-testid="art-pic-slide" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.art.info.k369abf')">
            <a-textarea
              v-model:value="editModel.art_pic_screenshot"
              :rows="3"
              :placeholder="$t('views.art.info.k9558d1')"
              data-testid="art-pic-screenshot"
            />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.art_name" data-testid="art-name" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k72cf37')">
                <a-input v-model:value="editModel.art_sub" data-testid="art-sub" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k6d20e5')">
                <a-input v-model:value="editModel.art_en" data-testid="art-en" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.kd5ce47')">
                <a-input
                  v-model:value="editModel.art_letter"
                  :maxlength="1"
                  data-testid="art-letter"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item label="TAG">
            <a-input
              v-model:value="editModel.art_tag"
              :placeholder="$t('views.art.info.kd41b8a')"
              data-testid="art-tag"
            />
          </a-form-item>

          <a-form-item :label="$t('views.common.remark')">
            <a-input v-model:value="editModel.art_remarks" data-testid="art-remarks" />
          </a-form-item>

          <a-form-item :label="$t('views.art.info.kf92860')">
            <a-auto-complete
              v-model:value="editModel.art_class"
              :options="artClassOptions"
              data-testid="art-class"
            />
          </a-form-item>

          <a-form-item :label="$t('views.art.info.intro')">
            <a-textarea v-model:value="editModel.art_blurb" :rows="2" data-testid="art-blurb" />
          </a-form-item>

          <div class="mac-art__pages">
            <div
              v-for="(page, idx) in pageList"
              :key="idx"
              class="mac-art__chapter"
              :class="{ 'mac-art__chapter--open': openChapterKeys.includes(String(idx)) }"
            >
              <div class="mac-art__chapter-head" @click="toggleChapter(idx)">
                <svg
                  class="mac-art__chapter-arrow"
                  viewBox="0 0 16 16"
                  width="14"
                  height="14"
                  fill="none"
                  aria-hidden="true"
                >
                  <path
                    d="M6 3.5 L11 8 L6 12.5"
                    stroke="currentColor"
                    stroke-width="1.8"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                  />
                </svg>
                <span class="mac-art__chapter-title">{{ page.title.trim() || $t('views.art.info.chapterNo', { no: idx + 1 }) }}</span>
                <span class="mac-art__chapter-count">{{ page.content ? $t('views.art.info.filled') : '' }}</span>
                <span class="mac-art__chapter-actions" @click.stop>
                  <a @click="addPage">{{ $t('views.art.info.k69d281') }}</a>
                  <a @click="clearPage(idx)">{{ $t('views.art.info.k4403fc') }}</a>
                  <a v-if="pageList.length > 1" class="mac-art__danger" @click="removePage(idx)">{{ $t('views.common.delete') }}</a>
                  <a v-if="idx > 0" @click="movePage(idx, -1)">{{ $t('views.art.info.k315eac') }}</a>
                  <a v-if="idx < pageList.length - 1" @click="movePage(idx, 1)">{{ $t('views.art.info.k17acd2') }}</a>
                </span>
              </div>
              <div v-if="openChapterKeys.includes(String(idx))" class="mac-art__chapter-body">
                <div class="mac-art__page-item">
                  <a-row :gutter="12">
                    <a-col :span="8">
                      <a-form-item :label="$t('views.art.info.k123f39')">
                        <a-input v-model:value="page.title" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="8">
                      <a-form-item :label="$t('views.common.remark')">
                        <a-input v-model:value="page.note" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <a-form-item :label="$t('views.art.info.body')">
                    <div data-testid="art-content">
                      <ArtContentEditor v-model="page.content" />
                    </div>
                  </a-form-item>
                </div>
              </div>
            </div>
          </div>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="other" :tab="$t('views.art.info.tabOther')">
        <a-form layout="vertical" :model="editModel" data-testid="art-extend-form">
          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.kb797f4')">
                <a-input v-model:value="editModel.art_up" placeholder="0-999" data-testid="art-up" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.kb40c9c')">
                <a-input v-model:value="editModel.art_down" placeholder="0-999" data-testid="art-down" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item label=" ">
                <a-button block @click="randomizeStats">{{ $t('views.art.info.k6709f4') }}</a-button>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.k3d0a29')">
                <a-input v-model:value="editModel.art_hits" placeholder="0-9999" data-testid="art-hits" />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.kdbd899')">
                <a-input
                  v-model:value="editModel.art_hits_month"
                  placeholder="0-9999"
                  data-testid="art-hits-month"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.k19f34e')">
                <a-input
                  v-model:value="editModel.art_hits_week"
                  placeholder="0-9999"
                  data-testid="art-hits-week"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.art.info.kfe1b14')">
                <a-input
                  v-model:value="editModel.art_hits_day"
                  placeholder="0-9999"
                  data-testid="art-hits-day"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k108db1')">
                <a-input v-model:value="editModel.art_score" placeholder="0-10" data-testid="art-score" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.kaf64c9')">
                <a-input
                  v-model:value="editModel.art_score_all"
                  placeholder="0-1000"
                  data-testid="art-score-all"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.kadf333')">
                <a-input
                  v-model:value="editModel.art_score_num"
                  placeholder="0-1000"
                  data-testid="art-score-num"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.points')">
                <a-input
                  v-model:value="editModel.art_points"
                  placeholder="0-65535"
                  data-testid="art-points"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.perPagePoints')">
                <a-input
                  v-model:value="editModel.art_points_detail"
                  placeholder="0-65535"
                  data-testid="art-points-detail"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k5b8503')">
                <a-input v-model:value="editModel.art_tpl" data-testid="art-tpl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.author')">
                <a-input v-model:value="editModel.art_author" data-testid="art-author" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.source')">
                <a-input v-model:value="editModel.art_from" data-testid="art-from" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.ke44a63')">
                <a-input v-model:value="editModel.art_jumpurl" data-testid="art-jumpurl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.visitPassword')">
                <a-input v-model:value="editModel.art_pwd" data-testid="art-pwd" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.art.info.k097722')">
                <a-input v-model:value="editModel.art_pwd_url" data-testid="art-pwd-url" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="art" :source="i18nSource" :source-pages="pageList" test-id-prefix="art" />
      </a-tab-pane>
    </a-tabs>

    <div class="mac-art-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.art.info.backList') }}</a-button>
        <a-button type="primary" data-testid="art-save-btn" :loading="saving" @click="submit">
          {{ $t('views.common.save') }}
        </a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { lookupOrFallback } from '@/composables/lookupForbiddenNotice'
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import ContentRelationPicker from '@/components/contentRelation/ContentRelationPicker.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import { useContentFieldOptions } from '@/composables/useContentFieldOptions'
  import { useTypeExtendOptions } from '@/composables/useTypeExtendOptions'
  import {
    ART_LEVEL_OPTIONS,
    ART_LOCK_OPTIONS,
    ART_STATUS_OPTIONS,
    fetchArtInfo,
    generateArtSeo,
    saveArt,
    typesToArtTree,
    type ArtTypeTreeNode,
  } from '@/api/art'
  import { fetchTypeList } from '@/api/type'
  import {
    applyArtInfo,
    artPagesFromApi,
    artRouteBase,
    artTypeOptions,
    emptyArtModel,
    emptyArtPage,
    randomizeArtStats,
    type ArtEditModel,
  } from '../artForm'
  import ArtContentEditor from '../ArtContentEditor.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { useAiEnhance } from '@/composables/useAiEnhance'

  const { t } = useI18n()

  defineOptions({ name: 'ArtInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const aiSeoLoading = ref(false)
  const activeTab = ref('base')
  const uptimeChecked = ref(true)
  const typeTree = ref<ArtTypeTreeNode[]>([])
  const pageList = ref([emptyArtPage(1)])
  const openChapterKeys = ref<string[]>(["0"])
  const editModel = reactive<ArtEditModel>(emptyArtModel())

  // ：普通文本字段后的「✨ AI」润色按钮（照 v10 插件 aicontent 的编辑页注入）
  const aiEnhanceRoot = ref<{ $el?: HTMLElement } | null>(null)
  useAiEnhance({
    root: () => aiEnhanceRoot.value?.$el,
    model: editModel as unknown as Record<string, unknown>,
    prefix: 'art',
    contentType: 'article',
    titleKey: 'art_name',
  })
  // ：多语言页签（正文按页）；保存只提交与加载时不同的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.art_name,
    sub: editModel.art_sub,
    tag: editModel.art_tag,
    remarks: editModel.art_remarks,
    class: editModel.art_class,
    blurb: editModel.art_blurb,
  }))

  const { options: globalArtClassOptions } = useContentFieldOptions('art')
  // ：扩展分类快捷选项按所选分类（子 → 父 → 全局），照 v10 `Type::extend()`
  const artClassOptions = useTypeExtendOptions(() => editModel.type_id).optionsFor('class', globalArtClassOptions)

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  const pageTitle = computed(() => (isEdit.value ? t('views.art.info.editArticle') : t('views.art.info.addArticle')))
  const typeOptions = computed(() => artTypeOptions(typeTree.value))

  function goBack() {
    router.push(`${artRouteBase(route.meta?.moduleKey)}/art/data`)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      const [data, types] = await Promise.all([
        fetchArtInfo(id > 0 ? id : undefined),
        lookupOrFallback(fetchTypeList(), { list: [], total: 0 }),
      ])
      applyArtInfo(editModel, data.info || {})
      pageList.value = artPagesFromApi(data.art_page_list)
      i18nOriginal = normalizeI18n('art', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
      typeTree.value = typesToArtTree(types.list || [])
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function toggleChapter(idx: number) {
    openChapterKeys.value = openChapterKeys.value.includes(String(idx))
      ? openChapterKeys.value.filter((k) => k !== String(idx))
      : [String(idx)]
  }

  function addPage() {
    pageList.value.push(emptyArtPage(pageList.value.length + 1))
    openChapterKeys.value = [String(pageList.value.length - 1)]
  }

  function removePage(idx: number) {
    pageList.value.splice(idx, 1)
    openChapterKeys.value = openChapterKeys.value
      .filter((k) => k !== String(idx))
      .map((k) => (Number(k) > idx ? String(Number(k) - 1) : k))
    pageList.value.forEach((page, i) => {
      page.page = i + 1
    })
  }

  function clearPage(idx: number) {
    pageList.value[idx].content = ''
  }

  function movePage(idx: number, step: number) {
    const target = pageList.value[idx + step]
    const current = pageList.value[idx]
    if (!target || !current) return
    const { title, note, content } = current
    current.title = target.title
    current.note = target.note
    current.content = target.content
    target.title = title
    target.note = note
    target.content = content
  }

  function randomizeStats() {
    randomizeArtStats(editModel)
  }

  async function submit() {
    if (!editModel.type_id) {
      message.warning(t('views.art.info.pleaseSelectCategory'))
      return
    }
    if (!editModel.art_name.trim()) {
      message.warning(t('views.art.info.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      const payload: Record<string, unknown> = {
        ...editModel,
        uptime: uptimeChecked.value ? 1 : 0,
        i18n: changedI18n('art', i18nOriginal, i18nModel.value),
      }
      payload['art_title[]'] = pageList.value.map((page) => page.title)
      payload['art_note[]'] = pageList.value.map((page) => page.note)
      payload['art_content[]'] = pageList.value.map((page) => page.content)
      await saveArt(payload)
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  async function generateSeo() {
    if (!isEdit.value) return message.warning(t('views.common.tip'))
    aiSeoLoading.value = true
    try {
      const result = await generateArtSeo(Number(route.query.id))
      message.info(String((result as any).seo?.title ?? t('views.common.seoGenerated')))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      aiSeoLoading.value = false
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
  .mac-art-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }

  .mac-art__danger {
    color: #ff4d4f;
  }

  .mac-art__chapter {
  overflow: hidden;
  background: #fff;
  border: 1px solid var(--mac-admin-line, #e8edf3);
  border-radius: 10px;
  transition: border-color 0.2s;
}

.mac-art__chapter + .mac-art__chapter {
  margin-top: 10px;
}

.mac-art__chapter:hover {
  border-color: #c9e9db;
}

.mac-art__chapter--open,
.mac-art__chapter--open:hover {
  border-color: #9fdfc4;
  box-shadow: 0 2px 10px rgb(64 204 146 / 10%);
}

.mac-art__chapter-head {
  position: relative;
  display: flex;
  gap: 10px;
  align-items: center;
  padding: 12px 16px;
  cursor: pointer;
  user-select: none;
}

.mac-art__chapter-head:hover {
  background: #fafcfb;
}

.mac-art__chapter-arrow {
  flex: none;
  color: var(--mac-admin-faint, #94a3b8);
  transition: transform 0.2s ease;
}

.mac-art__chapter--open .mac-art__chapter-arrow {
  color: var(--mac-admin-brand, #40cc92);
  transform: rotate(90deg);
}

.mac-art__chapter-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--mac-admin-ink, #1a2233);
  font-weight: 500;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.mac-art__chapter--open .mac-art__chapter-title {
  color: var(--mac-admin-brand-deep, #2db87d);
}

.mac-art__chapter-count {
  flex: none;
  padding: 1px 8px;
  color: var(--mac-admin-brand-deep, #2db87d);
  background: var(--mac-admin-brand-soft, #e4f8f0);
  border-radius: 999px;
  font-size: 12px;
}

.mac-art__chapter-actions {
  display: inline-flex;
  flex: none;
  gap: 14px;
  align-items: center;
  padding-left: 14px;
  opacity: 0;
  transition: opacity 0.15s;
}

.mac-art__chapter-head:hover .mac-art__chapter-actions,
.mac-art__chapter-head:focus-within .mac-art__chapter-actions,
.mac-art__chapter--open .mac-art__chapter-actions {
  opacity: 1;
}

.mac-art__chapter-actions a {
  color: var(--mac-admin-muted, #64748b);
}

.mac-art__chapter-actions a:hover {
  color: var(--mac-admin-brand, #40cc92);
}

.mac-art__chapter-actions .mac-art__danger:hover {
  color: var(--mac-admin-error, #ef4444);
}

.mac-art__chapter-body {
  padding: 4px 16px 16px;
  border-top: 1px solid var(--mac-admin-line, #e8edf3);
}

.mac-art__pages {
  display: block;
  margin-top: 4px;
}

.mac-art__page-item {
    margin-bottom: 12px;
    padding-bottom: 12px;
    border-bottom: 1px dashed #f0f0f0;
  }
  /* ：关联字段输入框 + 「查询数据」按钮同一行 */
  .mac-relation-field {
    display: flex;
    gap: 8px;
  }
</style>
