import antdLocale from 'ant-design-vue/es/locale/de_DE';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./de/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'de'),
    antdLocale,
  },
};
