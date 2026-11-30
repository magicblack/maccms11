const path = require('node:path')

const openApiPath = path.resolve(__dirname, '../docs/contracts/openapi.yaml')

/** @type {import('orval').Config} */
module.exports = {
  maccmsV11: {
    input: openApiPath,
    output: {
      mode: 'tags',
      target: './src/api/generated/endpoints',
      schemas: './src/api/generated/models',
      client: 'fetch',
      clean: true,
      prettier: false,
      override: {
        mutator: {
          path: './src/adapters/http/openapiMutator.ts',
          name: 'openapiMutator',
        },
        fetch: {
          includeHttpResponseReturnType: false,
        },
      },
    },
  },
}
