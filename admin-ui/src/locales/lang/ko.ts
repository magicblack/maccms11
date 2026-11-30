import antdLocale from 'ant-design-vue/es/locale/ko_KR';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./ko/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'ko'),
    antdLocale,
  },
};
