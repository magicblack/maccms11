<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.website.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="website-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.website.info.category')" required>
                <a-select
                  v-model:value="editModel.type_id"
                  :options="typeOptions"
                  :placeholder="$t('views.website.info.selectCategory')"
                  data-testid="website-type"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.website.info.recommend')">
                <div
                  data-testid="website-level"
                  :data-option-labels="WEBSITE_LEVEL_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.website_level"
                    :options="WEBSITE_LEVEL_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <div
                  data-testid="website-status"
                  :data-option-labels="WEBSITE_STATUS_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.website_status"
                    :options="WEBSITE_STATUS_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.website.info.lock')">
                <div
                  data-testid="website-lock"
                  :data-option-labels="WEBSITE_LOCK_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.website_lock"
                    :options="WEBSITE_LOCK_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.website.info.ke44a63')" required>
                <a-input
                  v-model:value="editModel.website_jumpurl"
                  placeholder="https://"
                  data-testid="website-url"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.website.info.color')">
                <a-input v-model:value="editModel.website_color" data-testid="website-color" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item label="LOGO">
                <MacImageUpload v-model="editModel.website_logo" data-testid="website-logo" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.website.info.coverImage')">
                <MacImageUpload v-model="editModel.website_pic" data-testid="website-pic" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.website_name" data-testid="website-name" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.website.info.k72cf37')">
                <a-input v-model:value="editModel.website_sub" data-testid="website-sub" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.website.info.k6d20e5')">
                <a-input v-model:value="editModel.website_en" data-testid="website-en" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.website.info.kd5ce47')">
                <a-input
                  v-model:value="editModel.website_letter"
                  :maxlength="1"
                  data-testid="website-letter"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.website.info.k2560b3')">
                <a-auto-complete v-model:value="editModel.website_area" :options="websiteAreaOptions" data-testid="website-area" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.website.info.language')">
                <a-input v-model:value="editModel.website_lang" data-testid="website-lang" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item label="TAG">
            <a-input
              v-model:value="editModel.website_tag"
              :placeholder="$t('views.website.info.kd41b8a')"
              data-testid="website-tag"
            />
          </a-form-item>

          <a-form-item :label="$t('views.website.info.kf92860')">
            <a-auto-complete
              v-model:value="editModel.website_class"
              :options="websiteClassOptions"
              :placeholder="$t('views.website.info.kd41b8a')"
              data-testid="website-class"
            />
          </a-form-item>

          <a-form-item :label="$t('views.common.remark')">
            <a-input v-model:value="editModel.website_remarks" data-testid="website-remarks" />
          </a-form-item>

          <a-form-item :label="$t('views.website.info.intro')">
            <a-textarea v-model:value="editModel.website_blurb" :rows="2" data-testid="website-blurb" />
          </a-form-item>

          <a-form-item :label="$t('views.common.detail')">
            <a-textarea
              v-model:value="editModel.website_content"
              :rows="6"
              data-testid="website-content"
            />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="other" :tab="$t('views.website.info.tabOther')">
        <a-form layout="vertical" :model="editModel">
          <a-form-item :label="$t('views.website.info.k5b8503')">
            <a-input v-model:value="editModel.website_tpl" data-testid="website-tpl" />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="website" :source="i18nSource" test-id-prefix="website" />
      </a-tab-pane>
    </a-tabs>

    <div class="mac-website-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.website.info.backList') }}</a-button>
        <a-checkbox v-if="isEdit" v-model:checked="uptimeChecked" data-testid="website-uptime">{{ $t('views.common.updateTime') }}</a-checkbox>
        <a-button type="primary" data-testid="website-save-btn" :loading="saving" @click="submit">
          {{ $t('views.common.save') }}
        </a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useTypeExtendOptions } from '@/composables/useTypeExtendOptions'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    WEBSITE_LEVEL_OPTIONS,
    WEBSITE_LOCK_OPTIONS,
    WEBSITE_STATUS_OPTIONS,
    fetchWebsiteInfo,
    saveWebsite,
    type WebsiteInfoResult,
    type WebsiteTypeTreeNode,
  } from '@/api/website'
  import {
    applyWebsiteInfo,
    emptyWebsiteModel,
    websiteRouteBase,
    websiteTypeOptions,
    type WebsiteEditModel,
  } from '../websiteForm'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'WebsiteInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const activeTab = ref('base')
  const typeTree = ref<WebsiteTypeTreeNode[]>([])
  const editModel = reactive<WebsiteEditModel>(emptyWebsiteModel())
  // ：多语言页签；保存只提交与加载时不同的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.website_name,
    sub: editModel.website_sub,
    area: editModel.website_area,
    language: editModel.website_lang,
    tag: editModel.website_tag,
    class: editModel.website_class,
    remarks: editModel.website_remarks,
    blurb: editModel.website_blurb,
    content: editModel.website_content,
  }))

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  // ：v10「更新时间」勾选，缺省勾选；不勾选时保存不刷新更新时间。
  const uptimeChecked = ref(true)
  const pageTitle = computed(() => (isEdit.value ? t('views.website.info.editWebsite') : t('views.website.info.addWebsite')))
  const typeOptions = computed(() => websiteTypeOptions(typeTree.value))
  // ：地区/扩展分类快捷选项按所选分类（子 → 父 → 全局），照 v10 `Type::extend()`
  const websiteExtend = useTypeExtendOptions(() => editModel.type_id)
  const websiteClassOptions = websiteExtend.optionsFor('class')
  const websiteAreaOptions = websiteExtend.optionsFor('area')

  function goBack() {
    router.push(`${websiteRouteBase(route.meta?.moduleKey)}/website/data`)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      const data = (await fetchWebsiteInfo(id > 0 ? id : undefined)) as WebsiteInfoResult
      typeTree.value = data.type_tree || []
      applyWebsiteInfo(editModel, data.info || {})
      i18nOriginal = normalizeI18n('website', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    if (!editModel.type_id) {
      message.warning(t('views.website.info.pleaseSelectCategory'))
      return
    }
    if (!editModel.website_name.trim()) {
      message.warning(t('views.website.info.pleaseFillName'))
      return
    }
    if (!editModel.website_jumpurl.trim()) {
      message.warning(t('views.website.info.k188098'))
      return
    }
    saving.value = true
    try {
      await saveWebsite({ ...editModel, uptime: uptimeChecked.value ? 1 : 0, i18n: changedI18n('website', i18nOriginal, i18nModel.value) })
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style scoped>
  .mac-website-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }
</style>
