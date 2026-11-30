<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs ref="aiEnhanceRoot" v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.vod.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="vod-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.vod.info.category')">
                <a-select
                  v-model:value="editModel.type_id"
                  :options="typeOptions"
                  allow-clear
                  :placeholder="$t('views.vod.info.selectCategory')"
                  data-testid="vod-type"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.vod.info.recommend')">
                <div
                  data-testid="vod-level"
                  :data-option-labels="VOD_LEVEL_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select v-model:value="editModel.vod_level" :options="VOD_LEVEL_OPTIONS" style="width: 100%" />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <div
                  data-testid="vod-status"
                  :data-option-labels="VOD_STATUS_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select v-model:value="editModel.vod_status" :options="VOD_STATUS_OPTIONS" style="width: 100%" />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.vod.info.lock')">
                <div
                  data-testid="vod-lock"
                  :data-option-labels="VOD_LOCK_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select v-model:value="editModel.vod_lock" :options="VOD_LOCK_OPTIONS" style="width: 100%" />
                </div>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k7bf2a8')">
                <div
                  data-testid="vod-isend"
                  :data-option-labels="VOD_ISEND_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select v-model:value="editModel.vod_isend" :options="VOD_ISEND_OPTIONS" style="width: 100%" />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kdaac75')">
                <div
                  data-testid="vod-copyright"
                  :data-option-labels="VOD_COPYRIGHT_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.vod_copyright"
                    :options="VOD_COPYRIGHT_OPTIONS"
                    style="width: 100%"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.titleColor')">
                <a-input v-model:value="editModel.vod_color" data-testid="vod-color" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.ka8cae1')">
                <a-input v-model:value="editModel.vod_behind" data-testid="vod-behind" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k0ef064')">
                <a-input v-model:value="editModel.vod_total" placeholder="0 - 9999" data-testid="vod-total" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k693834')">
                <a-input v-model:value="editModel.vod_serial" data-testid="vod-serial" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k4359bf')">
                <a-input v-model:value="editModel.vod_pubdate" data-testid="vod-pubdate" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.actor')">
                <a-input v-model:value="editModel.vod_actor" data-testid="vod-actor" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.director')">
                <a-input v-model:value="editModel.vod_director" data-testid="vod-director" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kced317')">
                <a-input v-model:value="editModel.vod_writer" data-testid="vod-writer" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.ke20e8f')">
                <a-input v-model:value="editModel.vod_tv" data-testid="vod-tv" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kdd15e8')">
                <a-input v-model:value="editModel.vod_weekday" data-testid="vod-weekday" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.videoDuration')">
                <a-input v-model:value="editModel.vod_duration" data-testid="vod-duration" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k5d92b8')">
                <a-input
                  v-model:value="editModel.vod_douban_score"
                  placeholder="0.0 - 10.0"
                  data-testid="vod-douban-score"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k736731')">
                <a-input v-model:value="editModel.vod_douban_id" :placeholder="$t('views.vod.info.k04bcd4')" data-testid="vod-douban-id" />
              </a-form-item>
            </a-col>
          </a-row>

          <!-- ：v10 vod/info.html 的关联视频 / 关联文章（「查询数据」勾选追加，存 relations，不是 reurl） -->
          <a-form-item :label="$t('views.vod.info.k00711b')">
            <div class="mac-relation-field">
              <a-input v-model:value="editModel.vod_rel_vod" :placeholder="$t('views.vod.info.relVodTip')" data-testid="vod-rel-vod" />
              <ContentRelationPicker v-model:value="editModel.vod_rel_vod" module="vod" testid="vod-rel-vod" />
            </div>
          </a-form-item>
          <a-form-item :label="$t('views.vod.info.relArt')">
            <div class="mac-relation-field">
              <a-input v-model:value="editModel.vod_rel_art" :placeholder="$t('views.vod.info.relArtTip')" data-testid="vod-rel-art" />
              <ContentRelationPicker v-model:value="editModel.vod_rel_art" module="art" testid="vod-rel-art" />
            </div>
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k853d2a')">
                <a-input v-model:value="editModel.vod_trysee" placeholder="0 - 9999" data-testid="vod-trysee" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.vod.info.coverImage')">
                <MacImageUpload v-model="editModel.vod_pic" data-testid="vod-pic" thumb @thumb="(v: string) => (editModel.vod_pic_thumb = v)" />
                <a-space class="mac-vod-info__ai-actions">
                  <a-button size="small" :loading="aiSeoLoading" @click="generateSeo">AI SEO</a-button>
                  <a-button size="small" :loading="aiCoverLoading" @click="generateCover">{{ $t('views.vod.info.aiCover') }}</a-button>
                  <a-button v-if="editModel.vod_pic_original" size="small" :loading="aiCoverLoading" @click="revertCover">{{ $t('views.art.k69de8d') }}</a-button>
                  <a-button v-if="isEdit && aivideoEntry" size="small" data-testid="vod-aivideo-generate" @click="openAivideo">{{ $t('views.aivideo.btnGenerate') }}</a-button>
                </a-space>
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.vod.info.k0f088d')">
                <MacImageUpload v-model="editModel.vod_pic_thumb" data-testid="vod-pic-thumb" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.vod.info.k151d4f')">
                <MacImageUpload v-model="editModel.vod_pic_slide" data-testid="vod-pic-slide" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.vod.info.k369abf')">
            <a-textarea
              v-model:value="editModel.vod_pic_screenshot"
              :rows="4"
              :placeholder="$t('views.vod.info.k9558d1')"
              data-testid="vod-pic-screenshot"
            />
          </a-form-item>

          <a-form-item :label="$t('views.vod.info.k46e805')">
            <PlayUrlEditor
              v-model="editModel.play_groups"
              :title-prefix="$t('views.vod.info.playPrefix')"
              :players="players"
              :servers="servers"
              uploadable
            />
          </a-form-item>

          <a-form-item :label="$t('views.vod.info.downloadAddress')">
            <PlayUrlEditor
              v-model="editModel.down_groups"
              :title-prefix="$t('views.vod.info.downPrefix')"
              :players="downloaders"
              :servers="servers"
              uploadable
            />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k8f30e9')">
                <a-auto-complete
                  v-model:value="editModel.vod_year"
                  :options="yearOptions"
                  :placeholder="$t('views.vod.info.k8f30e9')"
                  data-testid="vod-year"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.vod_name" data-testid="vod-name" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k72cf37')">
                <a-input v-model:value="editModel.vod_sub" data-testid="vod-sub" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="16">
              <a-form-item :label="$t('views.vod.info.k6d20e5')">
                <a-input v-model:value="editModel.vod_en" data-testid="vod-en" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kd5ce47')">
                <a-input v-model:value="editModel.vod_letter" :maxlength="1" data-testid="vod-letter" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item label="TAG">
            <a-auto-complete
              v-model:value="editModel.vod_tag"
              :options="tagOptions"
              :placeholder="$t('views.vod.info.k4b2e38')"
              data-testid="vod-tag"
            />
          </a-form-item>

          <a-form-item :label="$t('views.common.remark')">
            <a-input v-model:value="editModel.vod_remarks" data-testid="vod-remarks" />
          </a-form-item>

          <a-form-item :label="$t('views.vod.info.kf92860')">
            <a-auto-complete
              v-model:value="editModel.vod_class"
              :options="classOptions"
              :placeholder="$t('views.vod.info.k4b2e38')"
              data-testid="vod-class"
            />
          </a-form-item>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k2560b3')">
                <a-auto-complete
                  v-model:value="editModel.vod_area"
                  :options="areaOptions"
                  :placeholder="$t('views.vod.info.k2560b3')"
                  data-testid="vod-area"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.language')">
                <a-auto-complete
                  v-model:value="editModel.vod_lang"
                  :options="langOptions"
                  :placeholder="$t('views.vod.info.language')"
                  data-testid="vod-lang"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k7d9adc')">
                <a-input v-model:value="editModel.vod_version" data-testid="vod-version" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k27cacc')">
                <a-input v-model:value="editModel.vod_state" data-testid="vod-state" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.vod.info.intro')">
            <a-textarea v-model:value="editModel.vod_blurb" :rows="3" data-testid="vod-blurb" />
          </a-form-item>

          <a-form-item :label="$t('views.vod.info.kea873c')">
            <VodRichText v-model="editModel.vod_content" :height="360" data-testid="vod-content" />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="other" :tab="$t('views.vod.info.tabOther')">
        <a-form layout="vertical" :model="editModel" data-testid="vod-other-form">
          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k6600c1')">
                <a-input v-model:value="editModel.vod_author" data-testid="vod-author" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kb9cfd3')">
                <a-input v-model:value="editModel.vod_jumpurl" data-testid="vod-jumpurl" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.points')">
                <a-input v-model:value="editModel.vod_points" placeholder="0 - 999999" data-testid="vod-points" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kbc5bfb')">
                <a-input
                  v-model:value="editModel.vod_points_play"
                  placeholder="0 - 999999"
                  data-testid="vod-points-play"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.downloadPoints')">
                <a-input
                  v-model:value="editModel.vod_points_down"
                  placeholder="0 - 999999"
                  data-testid="vod-points-down"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <!-- ：v10 影片表单可手改的人气字段（真实访问/点赞仍自动累加，只提交显式改过的键） -->
          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.hits')">
                <a-input v-model:value="editModel.vod_hits" placeholder="0 - 4294967295" data-testid="vod-hits" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.hitsDay')">
                <a-input v-model:value="editModel.vod_hits_day" placeholder="0 - 4294967295" data-testid="vod-hits-day" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.hitsWeek')">
                <a-input v-model:value="editModel.vod_hits_week" placeholder="0 - 4294967295" data-testid="vod-hits-week" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.hitsMonth')">
                <a-input v-model:value="editModel.vod_hits_month" placeholder="0 - 4294967295" data-testid="vod-hits-month" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.up')">
                <a-input v-model:value="editModel.vod_up" placeholder="0 - 16777215" data-testid="vod-up" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.down')">
                <a-input v-model:value="editModel.vod_down" placeholder="0 - 16777215" data-testid="vod-down" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kb188a6')">
                <a-input v-model:value="editModel.vod_tpl" data-testid="vod-tpl" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.ka9013c')">
                <a-input v-model:value="editModel.vod_tpl_play" data-testid="vod-tpl-play" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k88f994')">
                <a-input v-model:value="editModel.vod_tpl_down" data-testid="vod-tpl-down" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k9a9863')">
                <a-input v-model:value="editModel.vod_pwd" data-testid="vod-pwd" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.passwordLink')">
                <a-input v-model:value="editModel.vod_pwd_url" data-testid="vod-pwd-url" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.k98e9fd')">
                <a-input v-model:value="editModel.vod_pwd_play" data-testid="vod-pwd-play" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kca9c79')">
                <a-input v-model:value="editModel.vod_pwd_play_url" data-testid="vod-pwd-play-url" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.ke2631a')">
                <a-input v-model:value="editModel.vod_pwd_down" data-testid="vod-pwd-down" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.kab4c98')">
                <a-input v-model:value="editModel.vod_pwd_down_url" data-testid="vod-pwd-down-url" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.vod.info.rejectRemark')">
                <a-input
                  v-model:value="editModel.vod_audit_remark"
                  :placeholder="$t('views.vod.info.k5ee8aa')"
                  data-testid="vod-audit-remark"
                />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="plot" :tab="$t('views.vod.info.k0657ae')">
        <div data-testid="vod-plot-editor">
          <div v-for="(row, idx) in editModel.plot_rows" :key="idx" class="mac-vod-info__plot-row">
            <div class="mac-vod-info__plot-head">
              <span class="mac-vod-info__plot-title">{{ $t('views.vod.info.k0657ae') }}{{ idx + 1 }}</span>
              <a-button size="small" danger @click="removePlot(idx)">{{ $t('views.common.delete') }}</a-button>
            </div>
            <a-form layout="vertical" :model="row">
              <a-form-item :label="$t('views.vod.info.k447b1e')">
                <a-input v-model:value="row.name" :placeholder="$t('views.vod.info.k447b1e')" />
              </a-form-item>
            </a-form>
            <VodRichText v-model="row.detail" :height="240" />
          </div>
          <a-button type="dashed" block @click="addPlot">{{ $t('views.vod.info.k1bbc7c') }}</a-button>
        </div>
      </a-tab-pane>
      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="vod" :source="i18nSource" test-id-prefix="vod" />
      </a-tab-pane>
    </a-tabs>

    <div class="mac-vod-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.vod.info.backList') }}</a-button>
        <a-checkbox v-if="isEdit" v-model:checked="uptimeChecked" data-testid="vod-uptime">{{ $t('views.common.updateTime') }}</a-checkbox>
        <a-button type="primary" data-testid="vod-save-btn" :loading="saving" @click="submit">{{ $t('views.common.save') }}</a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import ContentRelationPicker from '@/components/contentRelation/ContentRelationPicker.vue'
  import PlayUrlEditor from '@/components/mac/PlayUrlEditor.vue'
  import VodRichText from '../VodRichText.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    VOD_COPYRIGHT_OPTIONS,
    VOD_ISEND_OPTIONS,
    VOD_LEVEL_OPTIONS,
    VOD_LOCK_OPTIONS,
    VOD_STATUS_OPTIONS,
    fetchVodInfo,
    generateVodCover,
    generateVodSeo,
    revertVodCover,
    saveVod,
  } from '@/api/vod'
  import { taskIdOf, waitContentAiTask } from '@/api/aiContentTask'
  import {
    applyVodInfo,
    emptyVodModel,
    vodModelToPayload,
    vodRouteBase,
    type VodEditModel,
  } from '../vodForm'
  import { useVodTypeOptions } from '@/composables/useVodTypeOptions'
  import { useTypeExtendOptions } from '@/composables/useTypeExtendOptions'
  import { useVodFieldOptions } from '@/composables/useVodFieldOptions'
  import { useVodPlayConfigOptions } from '@/composables/useVodPlayConfigOptions'
  import { useI18n } from '@/hooks/useI18n'
  import { useAiEnhance } from '@/composables/useAiEnhance'
import { fetchAivideoEntryVisible } from '@/api/aivideo'

  const { t } = useI18n()

  defineOptions({ name: 'VodInfoPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const aiSeoLoading = ref(false)
  // 离页时取消 AI SEO 轮询（最多 80 次 x 2.5 秒），否则离开后还在后台打请求、还会在别的页面弹提示
  const seoAbort = new AbortController()
  onBeforeUnmount(() => seoAbort.abort())
  const aiCoverLoading = ref(false)
  const activeTab = ref('base')
  const editModel = reactive<VodEditModel>(emptyVodModel())

  // ：普通文本字段后的「✨ AI」润色按钮（照 v10 插件 aicontent 的编辑页注入）
  const aiEnhanceRoot = ref<{ $el?: HTMLElement } | null>(null)
  useAiEnhance({
    root: () => aiEnhanceRoot.value?.$el,
    model: editModel as unknown as Record<string, unknown>,
    prefix: 'vod',
    contentType: 'video',
    titleKey: 'vod_name',
  })
  // ：多语言页签；保存只提交与加载时不同的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.vod_name,
    sub: editModel.vod_sub,
    tag: editModel.vod_tag,
    remarks: editModel.vod_remarks,
    class: editModel.vod_class,
    area: editModel.vod_area,
    language: editModel.vod_lang,
    version: editModel.vod_version,
    state: editModel.vod_state,
    blurb: editModel.vod_blurb,
    content: editModel.vod_content,
  }))

  const { typeOptions } = useVodTypeOptions()
  const fieldOptions = useVodFieldOptions()
  const { tagOptions } = fieldOptions
  // ：地区/语言/年份/扩展分类的快捷选项按所选分类的扩展选项（子 → 父 → 全局），照 v10 `Type::extend()`
  const { optionsFor } = useTypeExtendOptions(() => editModel.type_id)
  const areaOptions = optionsFor('area', fieldOptions.areaOptions)
  const langOptions = optionsFor('lang', fieldOptions.langOptions)
  const yearOptions = optionsFor('year', fieldOptions.yearOptions)
  const classOptions = optionsFor('class', fieldOptions.classOptions)
  const { players, servers, downloaders } = useVodPlayConfigOptions()

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  // ：v10「更新时间」勾选，缺省勾选；不勾选时保存不刷新更新时间。
  const uptimeChecked = ref(true)
  const pageTitle = computed(() => (isEdit.value ? t('views.vod.info.editVideo') : t('views.vod.info.addVideo')))

  function goBack() {
    router.push(`${vodRouteBase(route.meta?.moduleKey)}/vod/data`)
  }

  function addPlot() {
    editModel.plot_rows.push({ name: '', detail: '' })
  }

  function removePlot(idx: number) {
    editModel.plot_rows.splice(idx, 1)
  }

  async function load() {
    const id = Number(route.query.id || 0)
    loading.value = true
    try {
      const data = await fetchVodInfo(id > 0 ? id : undefined)
      applyVodInfo(editModel, data.info || {})
      i18nOriginal = normalizeI18n('vod', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    if (!editModel.type_id) {
      message.warning(t('views.vod.info.pleaseSelectCategory'))
      return
    }
    if (!String(editModel.vod_name || '').trim()) {
      message.warning(t('views.vod.info.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      await saveVod({
        ...vodModelToPayload(editModel),
        uptime: uptimeChecked.value ? 1 : 0,
        i18n: changedI18n('vod', i18nOriginal, i18nModel.value),
      })
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /**
   * AI SEO 生成是**入队**语义：拿到 `task_id` 要轮询 `GET /admin/ai/content/tasks/{id}` 才算完成
   * （同步返回 `seo` 的走同步分支，不必轮询）。
   */
  async function generateSeo() {
    if (!isEdit.value) return message.warning(t('views.common.tip'))
    aiSeoLoading.value = true
    try {
      const result = await generateVodSeo(Number(route.query.id))
      const taskId = taskIdOf(result)
      const task = taskId ? await waitContentAiTask(taskId, { signal: seoAbort.signal }) : null
      if (task?.state === 'failed') {
        // 入队后跑失败也要如实报错，不能因为「请求发出去了」就当成功
        throw new Error(String(task.error || t('views.vod.aiSeoFailed')))
      }
      message.info(String((result as any).seo?.title ?? t('views.vod.aiSeoDone')))
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      const reason = e instanceof Error ? e.message : ''
      if (reason === 'content_ai_task_aborted') return
      message.error(reason === 'content_ai_task_timeout' ? t('views.vod.aiTaskTimeout') : reason || t('views.common.saveFailed'))
    } finally {
      aiSeoLoading.value = false
    }
  }

  async function generateCover() {
    if (!isEdit.value) return message.warning(t('views.common.tip'))
    aiCoverLoading.value = true
    try {
      const result = await generateVodCover(Number(route.query.id))
      const cover = (result as any).cover
      if (cover) {
        editModel.vod_pic = cover.pic
        editModel.vod_pic_thumb = cover.pic_thumb
        editModel.vod_pic_original = cover.pic_original
      }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      aiCoverLoading.value = false
    }
  }

  async function revertCover() {
    aiCoverLoading.value = true
    try {
      const result = await revertVodCover(Number(route.query.id))
      const cover = (result as any).cover
      if (cover) {
        editModel.vod_pic = cover.pic
        editModel.vod_pic_thumb = cover.pic_thumb
        editModel.vod_pic_original = cover.pic_original
      }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      aiCoverLoading.value = false
    }
  }

  /** AI 短视频插件：插件启用且配好服务时显示「生成宣传片」；没有 aivideo.read 权限时接口 403，按钮不显示 */
  const aivideoEntry = ref(false)
  async function loadAivideoEntry() {
    try {
      aivideoEntry.value = await fetchAivideoEntryVisible()
    } catch {
      aivideoEntry.value = false
    }
  }

  /** v10 在新窗口打开任务台并带上影片 id */
  function openAivideo() {
    const href = router.resolve({ path: '/mac/11/addon/aivideo', query: { vod_id: String(route.query.id) } }).href
    window.open(href, '_blank')
  }

  onMounted(() => {
    load()
    if (isEdit.value) loadAivideoEntry()
  })
</script>

<style scoped>
  .mac-vod-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }

  .mac-vod-info__ai-actions {
    margin-top: 8px;
  }

  .mac-vod-info__plot-row {
    margin-bottom: 16px;
    padding-bottom: 12px;
    border-bottom: 1px solid #f0f0f0;
  }

  .mac-vod-info__plot-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
  }

  .mac-vod-info__plot-title {
    color: #1a2233;
    font-size: 13px;
    font-weight: 600;
  }
  /* ：关联字段输入框 + 「查询数据」按钮同一行 */
  .mac-relation-field {
    display: flex;
    gap: 8px;
  }
</style>
