import antdLocale from 'ant-design-vue/es/locale/pt_PT';
import { genMessage } from '../helper';

const modulesFiles = import.meta.glob<Recordable>('./pt/**/*.json', { eager: true });

export default {
  message: {
    ...genMessage(modulesFiles, 'pt'),
    antdLocale,
  },
};
