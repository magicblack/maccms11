import outsideLayout from './outsideLayout';
import basic from './basic';
import { t } from '@/hooks/useI18n';
import type { RouteRecordRaw } from 'vue-router';

export const rootRoute: RouteRecordRaw = {
  path: '/',
  name: 'Layout',
  redirect: '/mac/1/welcome',
  component: () => import('@/layout/index.vue'),
  meta: {
    title: t('components.layoutGlobal.routeRootTitle'),
  },
  children: [],
};

export const basicRoutes: Array<RouteRecordRaw> = [
  rootRoute,
  // Layout之外的路由
  ...outsideLayout,
  // 基础路由
  ...basic,
];
