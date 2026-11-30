import antdLocale from 'ant-design-vue/es/locale/fr_FR';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./fr/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'fr'),
    antdLocale,
  },
};
