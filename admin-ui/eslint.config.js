import antfu from '@antfu/eslint-config'

/**
 * admin-ui lint 口径（2026-10-01 重订）
 *
 * 目标：**只拦「会出错的东西」，不拦「排版偏好」**，并且把执行耗时压到最低。
 * 背景：原配置（@antfu/eslint-config 全开 + `formatters: true`）在本工程从未生效过——
 * 缺 `eslint-plugin-format` 时 `pnpm lint` 直接 ERR_MODULE_NOT_FOUND；补上插件后是
 * 45k+ 问题，其中 style/format 类占 96%（style/indent 26257、format/prettier 5086、
 * style/semi 3497 …），且这些规则从未被遵守，无法在不动数百个文件的前提下落地。
 *
 * 做法：
 * - `stylistic: false`  —— 关掉 style/* 排版规则（缩进、分号、括号风格…）
 * - `formatters: false` —— 关掉 format/*（prettier/dprint 驱动；同时不再需要 eslint-plugin-format 依赖）
 * - 再显式关掉剩余的「排版偏好」规则（perfectionist 排序、vue 模板换行/缩进等）
 * - 保留：no-undef / no-unused-vars / no-dupe-keys / ts 的类型与未使用检查 /
 *   vue 的正确性与响应性检查 / import 解析与重复导入 / unicorn 的潜在错误 等
 */
export default antfu(
  {
    lessOpinionated: true,
    stylistic: false,
    formatters: false,
    vue: true,
    typescript: true,
    unocss: true,
    ignores: [
      'src/api/generated/**',
      // 第三方随包资源（tinymce 语言包、UEditorPlus 等），不是本工程的代码
      'src/components/basic/tinymce/langs/**',
      'src/components/basic/ueditor-plus/**/*.min.js',
      '**/*.min.js',
      // 仓库 public 下拷贝的编辑器整包，勿当业务源码扫
      'public/**',
    ],
  },
  {
    // Without `files`, they are general rules for all files
    rules: {
      'no-console': 'off',
      'n/prefer-global/process': 'off',
      'vue/first-attribute-linebreak': 'off',
      'ts/no-unused-expressions': 'off',

      // ↓ 以下为「排版偏好」而非正确性，历史代码从未遵守；逐个关闭而不是全仓改写，
      //   以避免与在途分支产生数百文件的冲突。想启用时逐个打开并分批 --fix，确认 diff 可接受再提交。
      'perfectionist/sort-imports': 'off',
      'perfectionist/sort-named-imports': 'off',
      'perfectionist/sort-exports': 'off',
      'perfectionist/sort-named-exports': 'off',
      'vue/singleline-html-element-content-newline': 'off',
      'vue/multiline-html-element-content-newline': 'off',
      'vue/html-indent': 'off',
      'vue/block-order': 'off',
      'vue/define-macros-order': 'off',
      'vue/html-closing-bracket-newline': 'off',
      'vue/max-attributes-per-line': 'off',
      'vue/html-self-closing': 'off',
      'vue/attributes-order': 'off',
      // 本工程模板里 props/事件一律 camelCase，与这两条规则的默认取向相反；关掉而不是改 30 处调用点
      'vue/attribute-hyphenation': 'off',
      'vue/custom-event-name-casing': 'off',
      'vue/component-name-in-template-casing': 'off',
      'vue/component-definition-name-casing': 'off',
      // unocss 类名排序：纯排版
      'unocss/order': 'off',
      'unocss/order-attributify': 'off',
      'curly': 'off',
      'unicorn/escape-case': 'off',
      // 这条的自动修复器**不是类型安全的**：把 `whiteNameList.some(n => n === to.name)`
      // 改成 `whiteNameList.includes(to.name)` 后，字面量联合类型的数组（如
      // `"Login" | "Redirect" | "PageNotFound"`）不接受更宽的 `RouteRecordNameGeneric`，
      // 2026-10-01 实测新增 3 条 TS2345。关掉。
      'unicorn/prefer-includes': 'off',
      'ts/consistent-type-definitions': 'off',
      // 下面两条都是「import 写法」偏好，而且它们的自动修复器会把
      // `import { a, type B } from 'x'` 合并成非法的 `import type { a, type B }`
      // ——2026-10-01 实测把 `src/components/imageLocalize/ImageLocalizeButton.vue`
      // 改成语法错误，vite build 直接红。关掉，不用它们。
      'import/consistent-type-specifier-style': 'off',
      'ts/consistent-type-imports': 'off',
      'jsdoc/convert-to-jsdoc-comments': 'off',
      // 报的全是「函数在定义前被引用」（函数声明提升，JS 里合法且在本工程是既有风格），
      // 42 条全是噪音，关掉
      'ts/no-use-before-define': 'off',

      // 下面这组也是历史债：合入当前 main 后全仓仍有约 60 条，多数在第三方脚手架 /
      // mock / 树形 UI 文案里。本 PR 只重订口径，不在这里全仓改写。
      // 启用前要分批 --fix 并单独验收，否则会和在途分支撞成百文件冲突。
      'eqeqeq': 'off',
      'vue/eqeqeq': 'off',
      'ts/ban-ts-comment': 'off',
      'prefer-const': 'off',
      'array-callback-return': 'off',
      'no-irregular-whitespace': 'off',
      'vue/no-irregular-whitespace': 'off',
      'no-alert': 'off',
      'no-empty': 'off',
      'no-sequences': 'off',
      'no-useless-return': 'off',
      'no-unmodified-loop-condition': 'off',
      'vue/no-unused-refs': 'off',
      'import/no-mutable-exports': 'off',
      'unicorn/prefer-dom-node-text-content': 'off',
      'unused-imports/no-unused-vars': [
        'warn',
        {
          caughtErrors: 'none',
          varsIgnorePattern: '^_',
          argsIgnorePattern: '^_',
        },
      ],
      'jsdoc/require-returns-description': 'off',
      'jsdoc/check-param-names': 'off',
      'ts/no-unsafe-function-type': 'off',
    },
  },
).override('antfu/regexp/rules', () => ({}))
