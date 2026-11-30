<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs v-model:active-key="activeTab">
      <a-tab-pane key="url" :tab="$t('views.cj.info.tabUrlRule')">
        <a-form layout="vertical" :model="editModel" data-testid="cj-edit-form">
          <a-form-item :label="$t('views.cj.info.k870802')" required>
            <a-input v-model:value="editModel.name" data-testid="cj-name" />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.cj.info.k508a2c')">
                <a-radio-group v-model:value="editModel.sourcecharset" data-testid="cj-charset">
                  <a-radio v-for="opt in CJ_CHARSET_OPTIONS" :key="opt.value" :value="opt.value">
                    {{ opt.label }}
                  </a-radio>
                </a-radio-group>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.cj.info.k607cb5')">
                <a-radio-group v-model:value="editModel.mid" data-testid="cj-mid">
                  <a-radio v-for="opt in CJ_MID_OPTIONS" :key="opt.value" :value="opt.value">
                    {{ $t(opt.labelKey) }}
                  </a-radio>
                </a-radio-group>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.cj.info.urlType')">
                <a-radio-group v-model:value="editModel.sourcetype" data-testid="cj-sourcetype">
                  <a-radio v-for="opt in CJ_SOURCE_TYPE_OPTIONS" :key="opt.value" :value="opt.value">
                    {{ $t(opt.labelKey) }}
                  </a-radio>
                </a-radio-group>
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item v-if="editModel.sourcetype === 1" :label="$t('views.cj.info.collectUrl')">
            <a-input
              v-model:value="editModel.urlpage"
              placeholder="http://www.example.com/list/(*).html"
              data-testid="cj-urlpage"
            />
          </a-form-item>

          <a-form-item v-if="editModel.sourcetype === 1" :label="$t('views.cj.info.k346b2c')">
            <div class="mac-cj__inline" data-testid="cj-pagesize">
              <span>{{ $t('views.cj.info.start') }}</span>
              <a-input v-model:value="editModel.pagesize_start" placeholder="0-65535" style="width: 100px" />
              <span>{{ $t('views.cj.info.end') }}</span>
              <a-input v-model:value="editModel.pagesize_end" placeholder="0-65535" style="width: 110px" />
              <span>{{ $t('views.cj.info.parNum') }}</span>
              <a-input v-model:value="editModel.par_num" placeholder="1-255" style="width: 80px" data-testid="cj-par-num" />
            </div>
          </a-form-item>

          <a-form-item v-if="editModel.sourcetype === 2" :label="$t('views.cj.info.collectUrl')">
            <a-textarea
              v-model:value="editModel.urlpage"
              :rows="4"
              :placeholder="$t('views.cj.info.k32c8ab')"
              data-testid="cj-urlpage"
            />
          </a-form-item>

          <a-form-item v-if="editModel.sourcetype === 3" :label="$t('views.cj.info.collectUrl')">
            <a-input v-model:value="editModel.urlpage" placeholder="http://..." data-testid="cj-urlpage" />
          </a-form-item>

          <a-form-item :label="$t('views.cj.info.urlConfig')">
            <div class="mac-cj__inline" data-testid="cj-url-filter">
              <span>{{ $t('views.cj.info.k663e10') }}</span>
              <a-input v-model:value="editModel.url_contain" style="width: 160px" />
              <span>{{ $t('views.cj.info.k2c735f') }}</span>
              <a-input v-model:value="editModel.url_except" style="width: 160px" />
            </div>
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.k010d8f')">
                <a-textarea v-model:value="editModel.url_start" :rows="3" data-testid="cj-url-start" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.kbaf25c')">
                <a-textarea v-model:value="editModel.url_end" :rows="3" data-testid="cj-url-end" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="content" :tab="$t('views.cj.info.tabContentRule')">
        <a-form layout="vertical" :model="editModel" data-testid="cj-content-form">
          <a-alert
            type="warning"
            show-icon
            class="mac-cj__tip"
            :message="$t('views.cj.info.wildcardTip', { token: CJ_WILDCARD_TOKEN })"
          />

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.kf25caf')">
                <a-textarea v-model:value="editModel.title_rule" :rows="2" data-testid="cj-title-rule" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.k5a87d5')">
                <a-textarea v-model:value="editModel.title_html_rule" :rows="2" data-testid="cj-title-html-rule" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.kc0577f')">
                <a-textarea v-model:value="editModel.type_rule" :rows="2" data-testid="cj-type-rule" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.ka1a0c7')">
                <a-textarea v-model:value="editModel.type_html_rule" :rows="2" data-testid="cj-type-html-rule" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.kc6fdb2')">
                <a-textarea v-model:value="editModel.content_rule" :rows="2" data-testid="cj-content-rule" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.k734116')">
                <a-textarea
                  v-model:value="editModel.content_html_rule"
                  :rows="2"
                  data-testid="cj-content-html-rule"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.cj.info.k4d7080')">
            <a-radio-group v-model:value="editModel.content_page_rule" data-testid="cj-content-page-rule">
              <a-radio v-for="opt in CJ_CONTENT_PAGE_RULE_OPTIONS" :key="opt.value" :value="opt.value">
                {{ $t(opt.labelKey) }}
              </a-radio>
            </a-radio-group>
          </a-form-item>

          <a-form-item v-if="editModel.content_page_rule === 2" :label="$t('views.cj.info.k2363c2')">
            <a-input v-model:value="editModel.content_nextpage" data-testid="cj-content-nextpage" />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.k31b58c')">
                <a-textarea
                  v-model:value="editModel.content_page_start"
                  :rows="3"
                  data-testid="cj-content-page-start"
                />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.cj.info.k9bb607')">
                <a-textarea
                  v-model:value="editModel.content_page_end"
                  :rows="3"
                  data-testid="cj-content-page-end"
                />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="diy" :tab="$t('views.cj.info.tabDiyRule')">
        <a-form layout="vertical" :model="editModel" data-testid="cj-diy-form">
          <a-button size="small" type="dashed" data-testid="cj-diy-add" @click="addDiyRule">{{ $t('views.cj.info.addGroup') }}</a-button>
          <div
            v-for="(item, idx) in editModel.customize_config"
            :key="idx"
            class="mac-cj__diy"
            data-testid="cj-diy-item"
          >
            <a-row :gutter="12">
              <a-col :span="11">
                <a-form-item :label="$t('views.cj.info.kb7a1e5')">
                  <a-input v-model:value="item.name" />
                </a-form-item>
              </a-col>
              <a-col :span="11">
                <a-form-item :label="$t('views.cj.info.k6d20e5')">
                  <a-input v-model:value="item.en_name" />
                </a-form-item>
              </a-col>
              <a-col :span="2" class="mac-cj__diy-del">
                <a @click="removeDiyRule(idx)">{{ $t('views.common.delete') }}</a>
              </a-col>
            </a-row>
            <a-form-item :label="$t('views.cj.info.k279f2c')">
              <a-textarea v-model:value="item.rule" :rows="2" />
            </a-form-item>
            <a-form-item :label="$t('views.cj.info.k2e5b3d')">
              <a-textarea v-model:value="item.html_rule" :rows="2" />
            </a-form-item>
          </div>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="program" :tab="$t('views.cj.info.tabProgram')">
        <a-alert type="info" show-icon :message="$t('views.cj.info.programHint')" class="mac-cj__tip" />
        <a-table
          :data-source="programRows"
          :columns="programColumns"
          :pagination="false"
          row-key="target"
          size="small"
          data-testid="cj-program-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'target'">
              <code>{{ record.target }}</code>
            </template>
            <template v-else-if="column.key === 'source'">
              <a-select
                :value="programSourceValue(record.target)"
                :mode="record.target === 'play_url' ? 'multiple' : undefined"
                :options="programSourceOptions"
                allow-clear
                style="width: 100%"
                :data-testid="`cj-program-source-${record.target}`"
                @change="(v: unknown) => setProgramSource(record.target, v)"
              />
            </template>
            <template v-else-if="column.key === 'convert'">
              <a-select
                v-model:value="editModel.program_convert[record.target]"
                mode="multiple"
                :options="programConvertOptions"
                style="width: 100%"
                :data-testid="`cj-program-convert-${record.target}`"
              />
            </template>
          </template>
        </a-table>
      </a-tab-pane>

      <a-tab-pane key="adv" :tab="$t('views.cj.info.tabAdvanced')">
        <a-form layout="vertical" :model="editModel" data-testid="cj-adv-form">
          <a-form-item :label="$t('views.cj.info.kd104a5')">
            <a-radio-group v-model:value="editModel.content_page" data-testid="cj-content-page">
              <a-radio v-for="opt in CJ_CONTENT_PAGE_OPTIONS" :key="opt.value" :value="opt.value">
                {{ $t(opt.labelKey) }}
              </a-radio>
            </a-radio-group>
          </a-form-item>

          <a-form-item :label="$t('views.cj.info.kd1abf0')">
            <a-radio-group v-model:value="editModel.coll_order" data-testid="cj-coll-order">
              <a-radio v-for="opt in CJ_COLL_ORDER_OPTIONS" :key="opt.value" :value="opt.value">
                {{ $t(opt.labelKey) }}
              </a-radio>
            </a-radio-group>
          </a-form-item>
        </a-form>
      </a-tab-pane>
    </a-tabs>

    <div class="mac-cj-info__footer">
      <a-space wrap>
        <a-button @click="goBack">{{ $t('views.cj.info.backList') }}</a-button>
        <a-button :loading="testing" data-testid="cj-preview-url-list" @click="runPreviewUrlList">
          {{ $t('views.cj.info.previewUrlList') }}
        </a-button>
        <a-button :disabled="!isEdit" :loading="testing" data-testid="cj-test-url-list" @click="runTestUrlList">
          {{ $t('views.cj.info.testList') }}
        </a-button>
        <a-button :disabled="!isEdit" :loading="testing" data-testid="cj-test-detail" @click="runTestDetail">
          {{ $t('views.cj.info.kef2d15') }}
        </a-button>
        <a-button type="primary" data-testid="cj-save-btn" :loading="saving" @click="submit">{{ $t('views.common.save') }}</a-button>
      </a-space>
    </div>

    <a-modal v-model:open="testOpen" :title="$t('views.cj.info.k67b644')" :width="720" :footer="null">
      <pre class="mac-cj__test-out">{{ testOutput }}</pre>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchCjInfo, previewCjListPageUrls, saveCjNode, testCjDetail, testCjUrlList } from '@/api/cj'
  import {
    CJ_CHARSET_OPTIONS,
    CJ_COLL_ORDER_OPTIONS,
    CJ_CONTENT_PAGE_OPTIONS,
    CJ_CONTENT_PAGE_RULE_OPTIONS,
    CJ_MID_OPTIONS,
    CJ_PROGRAM_CONVERT_OPTIONS,
    CJ_PROGRAM_TARGETS,
    CJ_SOURCE_TYPE_OPTIONS,
    applyCjInfo,
    cjRouteBase,
    emptyCjModel,
    emptyDiyRule,
    programToApi,
    type CjEditModel,
  } from '../cjForm'
  import { useI18n } from '@/hooks/useI18n'

  /** v10 采集规则的通配符语法，规则里就写这几个字，不随界面语言变 */
  const CJ_WILDCARD_TOKEN = '[内容]' // i18n-ignore：v10 采集规则语法

  const { t } = useI18n()

  defineOptions({ name: 'CjInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const testing = ref(false)
  const testOpen = ref(false)
  const testOutput = ref('')
  const activeTab = ref('url')
  const editModel = reactive<CjEditModel>(emptyCjModel())

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  const pageTitle = computed(() => (isEdit.value ? t('views.cj.info.editRule') : t('views.cj.info.addRule')))

  /** 发布方案：按节点模块列出全部目标字段（v10 `program.html` 每列一行） */
  const programRows = computed(() => (CJ_PROGRAM_TARGETS[editModel.mid] || CJ_PROGRAM_TARGETS[1]).map((target) => ({ target })))
  const programColumns = computed(() => [
    { title: t('views.cj.info.programTarget'), key: 'target', width: 160 },
    { title: t('views.cj.info.programSource'), key: 'source' },
    { title: t('views.cj.info.programConvert'), key: 'convert', width: 320 },
  ])
  /** 来源：内置标题/分类/内容，加上自定义规则里填了标识与名称的字段 */
  const programSourceOptions = computed(() => [
    { label: t('views.cj.info.sourceTitle'), value: 'title' },
    { label: t('views.cj.info.sourceType'), value: 'type' },
    { label: t('views.cj.info.sourceContent'), value: 'content' },
    ...editModel.customize_config
      .filter((row) => row.en_name.trim() && row.name.trim())
      .map((row) => ({ label: `${row.name}（${row.en_name}）`, value: row.en_name.trim() })),
  ])
  const programConvertOptions = computed(() => CJ_PROGRAM_CONVERT_OPTIONS.map((opt) => ({ label: t(opt.labelKey), value: opt.value })))

  function programSourceValue(target: string) {
    const list = editModel.program_map[target] || []
    return target === 'play_url' ? list : list[0]
  }

  function setProgramSource(target: string, value: unknown) {
    const list = (Array.isArray(value) ? value : [value]).filter((x): x is string => typeof x === 'string' && x !== '')
    if (list.length) {
      editModel.program_map[target] = list
    } else {
      delete editModel.program_map[target]
    }
  }

  function goBack() {
    router.push(`${cjRouteBase(route.meta?.moduleKey)}/cj/index`)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      if (id > 0) {
        const data = await fetchCjInfo(id)
        applyCjInfo(editModel, (data.data || {}) as Record<string, unknown>)
      } else {
        applyCjInfo(editModel, {})
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function addDiyRule() {
    editModel.customize_config.push(emptyDiyRule())
  }

  function removeDiyRule(idx: number) {
    editModel.customize_config.splice(idx, 1)
  }

  function listPageUrlForTest(): string {
    const raw = editModel.urlpage.trim()
    if (!raw) return ''
    if (editModel.sourcetype === 1) {
      return raw.replace('(*)', String(editModel.pagesize_start || 1))
    }
    return raw.split(/\r?\n/).map((s) => s.trim()).filter(Boolean)[0] || raw
  }

  /** 用表单里尚未保存的规则离线生成全部列表页网址（不请求目标站） */
  async function runPreviewUrlList() {
    if (!editModel.urlpage.trim()) {
      message.warning(t('views.cj.info.k6b8f9b'))
      return
    }
    testing.value = true
    try {
      const items = await previewCjListPageUrls({ ...editModel })
      testOutput.value = items.join('\n')
      testOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.cj.info.testFailed'))
    } finally {
      testing.value = false
    }
  }

  async function runTestUrlList() {
    const url = listPageUrlForTest()
    if (!url) {
      message.warning(t('views.cj.info.k6b8f9b'))
      return
    }
    testing.value = true
    try {
      const items = await testCjUrlList(editModel.nodeid, url)
      testOutput.value = JSON.stringify(items, null, 2)
      testOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.cj.info.testFailed'))
    } finally {
      testing.value = false
    }
  }

  async function runTestDetail() {
    const url = window.prompt(t('views.cj.info.kf119ea'))
    if (!url?.trim()) return
    testing.value = true
    try {
      const data = await testCjDetail(editModel.nodeid, url.trim())
      testOutput.value = JSON.stringify(data, null, 2)
      testOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.cj.info.testFailed'))
    } finally {
      testing.value = false
    }
  }

  async function submit() {
    if (!editModel.name.trim()) {
      message.warning(t('views.cj.info.k411cac'))
      return
    }
    const programConfig = programToApi(editModel)
    if (Object.keys(programConfig.map).length && !programConfig.map.name) {
      activeTab.value = 'program'
      message.warning(t('views.cj.info.programNameRequired'))
      return
    }
    saving.value = true
    try {
      await saveCjNode({ ...editModel, program_config: programConfig })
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
      activeTab.value = 'url'
      load()
    },
  )
</script>

<style lang="less" scoped>
  .mac-cj-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }

  .mac-cj__tip {
    margin-bottom: 12px;
  }

  .mac-cj__inline {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .mac-cj__diy {
    margin-top: 12px;
    padding-top: 8px;
    border-top: 1px dashed #f0f0f0;
  }

  .mac-cj__diy-del {
    display: flex;
    align-items: center;
    padding-top: 30px;
  }

  .mac-cj__test-out {
    margin: 0;
    max-height: 480px;
    overflow: auto;
    font-size: 12px;
    white-space: pre-wrap;
    word-break: break-all;
  }
</style>
