<template>
  <!-- ：后台会员类列表的会员列，照 v10 后台列表「头像 + 名字（昵称优先）」，另附会员 id；会员不存在时只显示 id。 -->
  <span class="mac-user-cell" :data-testid="testid">
    <img v-if="portrait" class="mac-user-cell__avatar" :src="portrait" alt="" loading="lazy" />
    <span class="mac-user-cell__name">{{ name || '—' }}</span>
    <span v-if="userId" class="mac-user-cell__id">#{{ userId }}</span>
  </span>
</template>

<script lang="ts" setup>
  defineOptions({ name: 'MacUserCell' })

  defineProps<{ userId?: number; name?: string; portrait?: string; testid?: string }>()
</script>

<style lang="less" scoped>
  .mac-user-cell {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
  }

  .mac-user-cell__avatar {
    width: 22px;
    height: 22px;
    flex: none;
    border-radius: 50%;
    object-fit: cover;
  }

  .mac-user-cell__name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-user-cell__id {
    flex: none;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
</style>
