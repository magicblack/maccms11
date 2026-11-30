import antdLocale from 'ant-design-vue/es/locale/ja_JP';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./ja/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'ja'),
    antdLocale,
  },
};
