import ui from './docker-ui.config'

/**
 * The smoke suite (cypress/e2e/smoke/): the main area of every app, opened by every persona that
 * works in it, plus the core actions. It runs on every pull request whatever changed, so it stays
 * small: `npm run lint` holds it to its time budget.
 */
export default {
  ...ui,
  e2e: {
    ...ui.e2e,
    specPattern: ['cypress/e2e/smoke/**/*.spec.js'],
  },
}
