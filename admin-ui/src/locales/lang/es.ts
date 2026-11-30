import antdLocale from 'ant-design-vue/es/locale/es_ES';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./es/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'es'),
    antdLocale,
  },
};
