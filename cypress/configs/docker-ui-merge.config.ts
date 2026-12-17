import { defineConfig } from 'cypress'

import ui from './docker-ui.config'

/**
 * Merge queue subset of the UI suite (cypress/e2e/ui/).
 *
 * Same suite setup as docker-ui.config.ts, narrowed to the specs that
 * cover sign-in and session and the people and family editors — the areas
 * where pull requests collide on a combined tree. The merge queue jobs in
 * build-test-package.yml run this config instead of the full UI config.
 *
 * The narrowing has to live in specPattern here: the run-cypress-tests
 * action omits --spec whenever SPLIT is set (any shard count, including
 * 1), so a caller's spec filter never reaches Cypress on that path and
 * the config's specPattern is the only selection that applies.
 */
export default defineConfig({
  ...ui,
  e2e: {
    ...ui.e2e,
    specPattern: [
      'cypress/e2e/ui/session/**/*.spec.js',
      'cypress/e2e/ui/people/people.editor-*.spec.js',
      'cypress/e2e/ui/people/person.editor-*.spec.js',
      'cypress/e2e/ui/family/family.editor-*.spec.js',
    ],
  },
})
