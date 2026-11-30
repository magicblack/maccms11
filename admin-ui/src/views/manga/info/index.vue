<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.manga.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="manga-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.manga.info.category')" required>
                <a-select
                  v-model:value="editModel.type_id"
                  allow-clear
                  :placeholder="$t('views.manga.info.selectCategory')"
                  :options="typeOptions"
                  data-testid="manga-type"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.manga.info.recommend')">
                <div
                  data-testid="manga-level"
                  :data-option-labels="MANGA_LEVEL_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.manga_level"
                    :options="MANGA_LEVEL_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <div
                  data-testid="manga-status"
                  :data-option-labels="MANGA_STATUS_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-radio-group v-model:value="editModel.manga_status">
                    <a-radio v-for="opt in MANGA_STATUS_OPTIONS" :key="opt.value" :value="opt.value">
                      {{ opt.label }}
                    </a-radio>
                  </a-radio-group>
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.manga.info.lock')">
                <div
                  data-testid="manga-lock"
                  :data-option-labels="MANGA_LOCK_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-radio-group v-model:value="editModel.manga_lock">
                    <a-radio v-for="opt in MANGA_LOCK_OPTIONS" :key="opt.value" :value="opt.value">
                      {{ opt.label }}
                    </a-radio>
                  </a-radio-group>
                </div>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.manga.info.color')">
                <a-input v-model:value="editModel.manga_color" placeholder="#000000" data-testid="manga-color" />
              </a-form-item>
            </a-col>
          </a-row>

          <!-- ：v10 manga/info.html 的关联视频 / 关联漫画（「查询数据」勾选追加） -->
          <a-form-item :label="$t('views.manga.info.relVod')">
            <div class="mac-relation-field">
              <a-input v-model:value="editModel.manga_rel_vod" :placeholder="$t('views.manga.info.relVodTip')" data-testid="manga-rel-vod" />
              <ContentRelationPicker v-model:value="editModel.manga_rel_vod" module="vod" testid="manga-rel-vod" />
            </div>
          </a-form-item>
          <a-form-item :label="$t('views.manga.info.relManga')">
            <div class="mac-relation-field">
              <a-input v-model:value="editModel.manga_rel_manga" :placeholder="$t('views.manga.info.relMangaTip')" data-testid="manga-rel-manga" />
              <ContentRelationPicker v-model:value="editModel.manga_rel_manga" module="manga" testid="manga-rel-manga" />
            </div>
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.coverImage')">
                <MacImageUpload v-model="editModel.manga_pic" data-testid="manga-pic" thumb @thumb="(v: string) => (editModel.manga_pic_thumb = v)" />
                <a-button size="small" :loading="aiSeoLoading" @click="generateSeo">AI SEO</a-button>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.k0f088d')">
                <MacImageUpload v-model="editModel.manga_pic_thumb" data-testid="manga-pic-thumb" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.k151d4f')">
                <MacImageUpload v-model="editModel.manga_pic_slide" data-testid="manga-pic-slide" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.manga.info.picScreenshot')">
            <a-textarea
              v-model:value="editModel.manga_pic_screenshot"
              :rows="3"
              :placeholder="$t('views.manga.info.picScreenshotPlaceholder')"
              data-testid="manga-pic-screenshot"
            />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.manga_name" data-testid="manga-name" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.k72cf37')">
                <a-input v-model:value="editModel.manga_sub" data-testid="manga-sub" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.manga.info.k6d20e5')">
                <a-input v-model:value="editModel.manga_en" data-testid="manga-en" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.kd5ce47')">
                <a-input
                  v-model:value="editModel.manga_letter"
                  :maxlength="1"
                  data-testid="manga-letter"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item label="TAG">
            <a-input
              v-model:value="editModel.manga_tag"
              :placeholder="$t('views.manga.info.kd41b8a')"
              data-testid="manga-tag"
            />
          </a-form-item>

          <a-form-item :label="$t('views.common.remark')">
            <a-input
              v-model:value="editModel.manga_remarks"
              :placeholder="$t('views.manga.info.k279594')"
              data-testid="manga-remarks"
            />
          </a-form-item>

          <a-form-item :label="$t('views.manga.info.kf92860')">
            <a-auto-complete
              v-model:value="editModel.manga_class"
              :options="mangaClassOptions"
              :placeholder="$t('views.manga.info.kd41b8a')"
              data-testid="manga-class"
            />
          </a-form-item>

          <a-form-item :label="$t('views.manga.info.intro')">
            <a-textarea v-model:value="editModel.manga_blurb" :rows="2" data-testid="manga-blurb" />
          </a-form-item>

          <a-form-item :label="$t('views.manga.info.mangaIntro')">
            <a-textarea
              v-model:value="editModel.manga_content"
              :rows="6"
              data-testid="manga-content"
            />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="chapter" :tab="$t('views.manga.info.tabData')">
        <a-form layout="vertical" :model="editModel" data-testid="manga-chapter-form">
          <a-form-item :label="$t('views.manga.info.k126c81')">
            <a-input
              v-model:value="editModel.manga_chapter_from"
              :placeholder="$t('views.manga.info.srcExample')"
              data-testid="manga-chapter-from"
            />
          </a-form-item>
          <a-form-item :label="$t('views.manga.info.k5aed3c')">
            <a-textarea
              v-model:value="editModel.manga_chapter_url"
              :rows="8"
              :placeholder="$t('views.manga.info.chapterFormat')"
              data-testid="manga-chapter-url"
            />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="other" :tab="$t('views.manga.info.tabOther')">
        <a-form layout="vertical" :model="editModel" data-testid="manga-extend-form">
          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.needPoints')">
                <a-input
                  v-model:value="editModel.manga_points"
                  placeholder="0-65535"
                  data-testid="manga-points"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.k44303a')">
                <a-input
                  v-model:value="editModel.manga_points_detail"
                  placeholder="0-65535"
                  data-testid="manga-points-detail"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.k6bc730')">
                <a-input v-model:value="editModel.manga_tpl" data-testid="manga-tpl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.author')">
                <a-input v-model:value="editModel.manga_author" data-testid="manga-author" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.source')">
                <a-input v-model:value="editModel.manga_from" data-testid="manga-from" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.ke44a63')">
                <a-input v-model:value="editModel.manga_jumpurl" data-testid="manga-jumpurl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.visitPassword')">
                <a-input v-model:value="editModel.manga_pwd" data-testid="manga-pwd" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.manga.info.kb8672a')">
                <a-input v-model:value="editModel.manga_pwd_url" data-testid="manga-pwd-url" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="manga" :source="i18nSource" test-id-prefix="manga" />
      </a-tab-pane>
    </a-tabs>

    <div class="mac-manga-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.manga.info.backList') }}</a-button>
        <a-checkbox v-if="isEdit" v-model:checked="uptimeChecked" data-testid="manga-uptime">{{ $t('views.common.updateTime') }}</a-checkbox>
        <a-button type="primary" data-testid="manga-save-btn" :loading="saving" @click="submit">
          {{ $t('views.common.save') }}
        </a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { lookupOrFallback } from '@/composables/lookupForbiddenNotice'
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useTypeExtendOptions } from '@/composables/useTypeExtendOptions'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import ContentRelationPicker from '@/components/contentRelation/ContentRelationPicker.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    MANGA_LEVEL_OPTIONS,
    MANGA_LOCK_OPTIONS,
    MANGA_STATUS_OPTIONS,
    fetchMangaInfo,
    generateMangaSeo,
    saveManga,
  } from '@/api/manga'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import {
    applyMangaInfo,
    emptyMangaModel,
    mangaRouteBase,
    mangaTypeOptions,
    type MangaEditModel,
  } from '../mangaForm'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MangaInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const aiSeoLoading = ref(false)
  const activeTab = ref('base')
  const mangaTypes = ref<TypeRow[]>([])
  const editModel = reactive<MangaEditModel>(emptyMangaModel())
  // ：多语言页签；保存只提交与加载时不同的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.manga_name,
    sub: editModel.manga_sub,
    tag: editModel.manga_tag,
    remarks: editModel.manga_remarks,
    class: editModel.manga_class,
    blurb: editModel.manga_blurb,
    content: editModel.manga_content,
  }))

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  // ：v10「更新时间」勾选，缺省勾选；不勾选时保存不刷新更新时间。
  const uptimeChecked = ref(true)
  const pageTitle = computed(() => (isEdit.value ? t('views.manga.info.editManga') : t('views.manga.info.addManga')))
  const typeOptions = computed(() => mangaTypeOptions(mangaTypes.value))
  // ：扩展分类快捷选项按所选分类（子 → 父 → 全局），照 v10 `Type::extend()`
  const mangaClassOptions = useTypeExtendOptions(() => editModel.type_id).optionsFor('class')

  function goBack() {
    router.push(`${mangaRouteBase(route.meta?.moduleKey)}/manga/data`)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      const [data, types] = await Promise.all([
        fetchMangaInfo(id > 0 ? id : undefined),
        lookupOrFallback(fetchTypeList(), { list: [], total: 0 }),
      ])
      applyMangaInfo(editModel, data.info || {})
      i18nOriginal = normalizeI18n('manga', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
      mangaTypes.value = types.list || []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    if (!editModel.type_id) {
      message.warning(t('views.manga.info.pleaseSelectCategory'))
      return
    }
    if (!editModel.manga_name.trim()) {
      message.warning(t('views.manga.info.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      await saveManga({ ...editModel, uptime: uptimeChecked.value ? 1 : 0, i18n: changedI18n('manga', i18nOriginal, i18nModel.value) })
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
      const result = await generateMangaSeo(Number(route.query.id))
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
  .mac-manga-info__footer {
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
