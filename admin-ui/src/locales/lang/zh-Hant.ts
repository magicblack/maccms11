import antdLocale from 'ant-design-vue/es/locale/zh_TW';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./zh-Hant/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'zh-Hant'),
    antdLocale,
  },
};
