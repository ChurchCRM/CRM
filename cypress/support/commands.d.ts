// ***********************************************
// Custom commands type definitions for Cypress
//
// This file must stay in sync with the real commands registered in
// cypress/support/api-commands.js and cypress/support/ui-commands.js.
// `npm run lint` (also run in CI) fails when a command is
// declared here but not defined, or defined but not declared.
// ***********************************************

declare namespace Cypress {
  interface Chainable {
    // ---------------------------------------------------------------
    // Session / login commands (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Create or reuse a cached login session
     * @param sessionName - Unique identifier for the cached session
     * @param username - Credential username
     * @param password - Credential password
     * @param options - Optional flags (forceLogin bypasses cached session)
     */
    /**
     * Read one required Cypress env value. Fails when the key is missing.
     */
    readEnv(key: string): Chainable<string>;

    /**
     * Load env keys for later synchronous reads via Cypress.testEnv().
     * Optional keys may be undefined; callers apply their own defaults.
     */
    rememberTestEnv(keys: string[]): Chainable<Record<string, unknown>>;

    /**
     * Sign in as the admin with cy.request (GET then POST /session/begin), no page load.
     */
    adminRequestLogin(options?: { clearAll?: boolean }): Chainable<void>;

    /**
     * Clear cookies and log in through the admin form. For sign-in specs only;
     * every other spec uses adminRequestLogin.
     */
    freshAdminFormLogin(options?: {
      clearAll?: boolean;
      path?: string;
      timeout?: number;
      visible?: boolean;
      enabled?: boolean;
      sessionCookie?: boolean;
    }): Chainable<void>;

    /**
     * Assert a staff page is signed in: the user menu is there and the sign-in form is not.
     */
    expectStaffSignedIn(options?: { timeout?: number }): Chainable<void>;
    waitUntilAppReady(path?: string, timeout?: number): Chainable<void>;
    dismissSystemNotifications(): Chainable<void>;

    setupLoginSession(
      sessionName: string,
      username: string,
      password: string,
      options?: { forceLogin?: boolean; validate?: () => void }
    ): Chainable<void>;

    /**
     * Ensure an admin session is active (optionally forcing a fresh login)
     */
    setupAdminSession(options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Request a church-sized export, wait until its file is ready, and yield that file.
     * A response that is not a preparing export (a redirect, a denial, an empty form) is yielded as-is.
     */
    downloadExport(options: string | Partial<Cypress.RequestOptions>): Chainable<Cypress.Response<any>>;

    /** Wait for one export and yield its file. */
    exportFile(id: number | string, encoding?: Cypress.RequestOptions["encoding"]): Chainable<Cypress.Response<any>>;

    /**
     * The file for an export a page started. The interception is the preparing response.
     */
    fileFromIntercept(
      interception: { response?: { body?: unknown; headers?: Record<string, unknown> }; body?: unknown; headers?: Record<string, unknown> },
      encoding?: Cypress.RequestOptions["encoding"],
    ): Chainable<Cypress.Response<any>>;

    /**
     * Start an export with an API key, wait until its file is ready, and yield that file.
     * The key is sent without the browser session, matching makePrivateAPICall.
     */
    downloadKeyedExport(key: string, url: string): Chainable<Cypress.Response<any>>;

    /**
     * Ensure a cached login session for a seed persona (cypress/support/personas-data.js)
     */
    setupPersonaSession(persona: string, options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Make an API request with a seed persona's key. Same contract as makePrivateAPICall.
     * @param persona - Persona name from cypress/support/personas-data.js
     */
    personaAPICall(
      persona: string,
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Ensure a standard session is active (optionally forcing a fresh login)
     */
    setupStandardSession(options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Ensure a no-finance user session is active (optionally forcing a fresh login)
     * Used to test that finance pages correctly deny access to non-finance users
     */
    setupNoFinanceSession(options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Ensure a no-ManageFundraisers user session is active (optionally forcing a fresh login)
     * Used to test that fundraiser pages correctly deny access to users without ManageFundraisers permission
     */
    setupNoManageFundraisersSession(options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Ensure a Finance-only (non-admin) user session is active.
     * finance.only user (id=904): Finance=1, Admin=0.
     * Used to verify Finance role can access fund CRUD and dashboard features without Admin.
     */
    setupFinanceOnlySession(options?: { forceLogin?: boolean }): Chainable<void>;

    /**
     * Ensure a ManageGroups-only (non-admin) user session is active.
     * managegroups.only user (id=905): ManageGroups=1, Admin=0.
     * Used to verify ManageGroups role can access Kiosk Manager without Admin.
     */
    setupManageGroupsOnlySession(options?: { forceLogin?: boolean }): Chainable<void>;

    /** Cached cookie session signed in with a form POST to /session/begin; for API specs. */
    setupAdminApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupStandardApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupNoFinanceApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupNoManageFundraisersApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupFinanceOnlyApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupManageGroupsOnlyApiSession(options?: { forceLogin?: boolean }): Chainable<void>;
    setupPersonaApiSession(persona: string, options?: { forceLogin?: boolean }): Chainable<void>;
    setupRequestSession(name: string, username: string, password: string, options?: { forceLogin?: boolean; validate?: () => void }): Chainable<void>;
    freshAdminApiLogin(): Chainable<void>;

    /**
     * Log in with arbitrary credentials in a dedicated cached session.
     * Set expectSuccess to false to skip the CRM cookie validation when the
     * credentials are expected to be rejected.
     * @param username - The username to authenticate with
     * @param password - The password to authenticate with
     * @param sessionName - cy.session() cache key (default: 'custom-session')
     * @param expectSuccess - Whether a successful login is expected (default: true)
     */
    loginWithCredentials(
      username: string,
      password: string,
      sessionName?: string,
      expectSuccess?: boolean
    ): Chainable<void>;

    /**
     * Set the locale-admin user's ui.locale preference to localeValue and establish
     * an authenticated browser session for that user.
     *
     * localeValue must be the locale field from src/locale/locales.json
     * (e.g. 'ar_EG', 'zh_CN', 'de_DE' — NOT the locale code).
     *
     * Designed for locale smoke tests only; never touches system-wide sLanguage config.
     * @param localeValue - The locale field value from locales.json
     */
    setupLocaleAdminSession(localeValue: string): Chainable<void>;

    // ---------------------------------------------------------------
    // Generic helpers (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Build a random string with prefix
     * @param prefixString - The prefix to prepend to the random string
     */
    buildRandom(prefixString: string): Chainable<string>;

    /**
     * Get element by test ID (data-cy or data-testid)
     * @param testId - The test ID to search for
     */
    getByTestId(testId: string): Chainable<JQuery<HTMLElement>>;

    // ---------------------------------------------------------------
    // API commands (cypress/support/api-commands.js)
    // ---------------------------------------------------------------

    /**
     * Make API request with admin privileges
     * @param method - HTTP method
     * @param url - Request URL
     * @param body - Request body
     * @param expectedStatus - Expected status code (default: 200)
     * @param timeoutMs - Optional per-request timeout override
     */
    makePrivateAdminAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Reopen a closed deposit as the admin, giving a reason
     * @param expectedStatus - 200 by default; cleanup passes [200, 404, 409] for a deposit that may be open or gone
     */
    reopenDeposit(depositId: number, expectedStatus?: number | number[]): Chainable<any>;

    /**
     * Effective value of a SystemConfig key, as a string
     * @param name - Config key, e.g. "bEnableSelfRegistration"
     */
    getSystemConfig(name: string): Chainable<string>;

    /**
     * POST /api/email/send as the admin, then send the queued batch through like the composer
     * does. Yields the send response plus `progress`, the batch's final state (null when
     * nothing was queued).
     * @param body - The send payload: personIds, familyIds, subject, body
     */
    sendComposerEmailNow(body: Record<string, unknown>): Chainable<any>;

    /**
     * Read the session CSRF token from a staff page that renders a form.
     * @param pageUrl - Page to read; defaults to the backup page
     */
    sessionCsrfToken(pageUrl?: string): Chainable<string>;

    /**
     * Restore a SystemConfig key to a value captured with getSystemConfig and verify it.
     * Does nothing when value is undefined (the capture never ran).
     * @param name - Config key
     * @param value - Value captured before the spec changed it
     */
    restoreSystemConfig(name: string, value: string | undefined): Chainable<void>;

    /**
     * Set a SystemConfig key through POST /admin/api/system/config/{name}, which applies
     * the same checks as the settings pages. Capture the value first and put it back
     * with restoreSystemConfig.
     */
    setSystemConfig(name: string, value: string | number): Chainable<any>;

    /** The calendars shared with members on Admin → Member Portal → Calendars, as {type, id}. */
    getMemberPortalCalendars(): Chainable<Array<{ type: string; id: number }>>;

    /**
     * Share these calendars with members (replacing the set). The portal has a Calendar page,
     * nav entry and home card while at least one is shared. Replaces the browser session cookie.
     */
    shareMemberPortalCalendars(visible: Array<{ type: string; id: number }>): Chainable<any>;

    /**
     * Clear the directory report "saved" user setting so directory options form defaults
     * are not overridden by a prior people/reports/directory POST (#11465).
     * @param userId - Person/user id (admin is 1)
     */
    clearDirectoryReportPrefs(userId?: number): Chainable<any>;

    /** Run the browser in the church's time zone (sTimeZone), the zone the server counts days in. */
    useChurchTimeZone(): Chainable<void>;

    /** Run the browser in the given IANA time zone, e.g. one that differs from the church's. */
    useBrowserTimeZone(timezoneId: string): Chainable<void>;

    /** Undo useChurchTimeZone or useBrowserTimeZone. */
    useHostTimeZone(): Chainable<void>;

    /**
     * Make API request with user privileges
     * @param method - HTTP method
     * @param url - Request URL
     * @param body - Request body
     * @param expectedStatus - Expected status code (default: 200)
     * @param timeoutMs - Optional per-request timeout override
     */
    makePrivateUserAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request as Finance-only user (grace.financeonly, Finance=1, Admin=0).
     * Used to verify Finance-role-but-not-Admin can access /finance/api/funds CRUD.
     */
    makePrivateFinanceOnlyAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request as ManageGroups-only user (kyle.kioskonly, ManageGroups=1, Admin=0).
     * Used to verify ManageGroups-role can access /kiosk/api/* endpoints.
     */
    makePrivateManageGroupsOnlyAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request as a Finance=0 user.
     * Used to assert that finance endpoints deny access to non-finance users.
     */
    makePrivateNoFinanceAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request as a Finance=1 / ManageFundraisers=0 user (seed user per_ID=96).
     * Used to assert that fundraiser endpoints require the ManageFundraisers permission.
     */
    makePrivateNoManageFundraisersAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request as a plain authenticated user (john.plainauth, no EditRecords/Admin)
     * Used for testing that read access is available to all authenticated users by default.
     * User has Notes=1 (passes AuthMiddleware) but no edit or admin capabilities.
     * @param method - HTTP method
     * @param url - Request URL
     * @param body - Request body
     * @param expectedStatus - Expected status code (default: 200)
     * @param timeoutMs - Optional per-request timeout override
     */
    makePrivatePlainAuthAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Sign in to the Member Portal as a person (id or email), with the
     * emailed code (cypress/support/member-session.js). The member rule is
     * opened to everyone for the spec.
     */
    signInAsMember(who: number | string, options?: { rememberDevice?: boolean; acceptLanguage?: string }): Chainable<any>;

    /** Put the member's session back in the browser, signing in the first time. */
    useMemberSession(who: number | string): Chainable<any>;

    /** A request in the member's session, asserting the status. */
    makeMemberAPICall(
      who: number | string,
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[]
    ): Chainable<any>;

    /** Forget the cached member sessions. */
    forgetMemberSessions(): Chainable<any>;

    /**
     * Make API request as judith.matthews (id=95) — usr_EditRecords=1,
     * usr_Notes=0, usr_Admin=0. Passes AuthMiddleware (has EditRecords) but
     * canReadNotes() returns false. Use for timeline "200 but notes stripped"
     * assertions.
     */
    makePrivateEditRecordsAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Zero-permission user (noperm.user, id=901): every permission flag 0,
     * Non-admin. Passes AuthMiddleware under the read-default
     * policy (#9003) with read-only access, so every write route must answer
     * 403 for it. Use to prove a write route carries a role gate at all.
     */
    makePrivateNoPermAPICall(
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Make API request with specific API key
     * @param key - API key to use
     * @param method - HTTP method
     * @param url - Request URL
     * @param body - Request body
     * @param expectedStatus - Expected status code (default: 200)
     * @param timeoutMs - Optional per-request timeout override
     */
    makePrivateAPICall(
      key: string,
      method: string,
      url: string,
      body?: any,
      expectedStatus?: number | number[],
      timeoutMs?: number
    ): Chainable<any>;

    /**
     * Modern API request command with enhanced error handling
     * @param options - Request options (same as cy.request)
     */
    apiRequest(options: any): Chainable<any>;

    // ---------------------------------------------------------------
    // Test-data helpers (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Create a person with a birthday through PersonEditor and yield their id
     * @param personData - First name, birth month/day/year and optional last name
     */
    createPersonWithBirthday(personData: {
      name: string;
      month?: number;
      day?: number;
      year?: number | null;
      lastName?: string;
      email?: string;
      createFamily?: boolean;
      familyId?: number;
      familyRole?: number;
    }): Chainable<number>;

    /**
     * Delete a person by searching for their name
     * @param name - The name of the person to delete
     */
    deletePersonByName(name: string): Chainable<void>;

    /**
     * Store a family's envelope number through the Envelope Manager as the admin, then sign out
     * @param familyId - The family to number
     * @param envelope - The envelope number; 0 clears it
     */
    setFamilyEnvelope(familyId: number, envelope: number): Chainable<void>;

    /**
     * Create multiple people via CSV import to bypass UI validation
     * @param peopleData - Object containing person data with birth date info
     */
    createPeopleViaCSV(peopleData: Record<string, any>): Chainable<void>;

    // ---------------------------------------------------------------
    // TomSelect commands (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Wait for TomSelect to initialize on an element
     * @param selector - CSS selector for the original select element
     */
    tomSelectReady(selector: string): Chainable<void>;

    /**
     * Select an option in a TomSelect dropdown by visible text
     * @param selector - CSS selector for the original select element
     * @param text - The text of the option to select
     */
    tomSelectByText(selector: string, text: string): Chainable<void>;

    /**
     * Select an option in a TomSelect dropdown by value (programmatically).
     * An empty string clears the selection.
     * @param selector - CSS selector for the original select element
     * @param value - The value (or values) of the option to select
     */
    tomSelectByValue(
      selector: string,
      value: string | number | Array<string | number>
    ): Chainable<void>;

    /**
     * Type and search in a TomSelect with remote/AJAX data
     * @param selector - CSS selector for the original select element
     * @param searchText - Text to search for
     * @param resultText - Text of the result to click (clicks the first result when omitted)
     */
    tomSelectSearch(
      selector: string,
      searchText: string,
      resultText?: string | null
    ): Chainable<void>;

    /**
     * Verify TomSelect is initialized on an element
     * @param selector - CSS selector for the original select element
     */
    tomSelectIsInitialized(selector: string): Chainable<void>;

    /**
     * Clear a TomSelect selection
     * @param selector - CSS selector for the original select element
     */
    tomSelectClear(selector: string): Chainable<void>;

    /**
     * Get the selected item elements of a TomSelect control
     * @param selector - CSS selector for the original select element
     */
    tomSelectGetSelected(selector: string): Chainable<JQuery<HTMLElement>>;

    // ---------------------------------------------------------------
    // Legacy select2 aliases — thin wrappers over the tomSelect* commands
    // ---------------------------------------------------------------

    /** @deprecated Use tomSelectByText */
    select2ByText(selector: string, text: string): Chainable<void>;

    /** @deprecated Use tomSelectByValue */
    select2ByValue(
      selector: string,
      value: string | number | Array<string | number>
    ): Chainable<void>;

    /** @deprecated Use tomSelectSearch */
    select2Search(
      selector: string,
      searchText: string,
      resultText?: string | null
    ): Chainable<void>;

    /** @deprecated Use tomSelectClear */
    select2Clear(selector: string): Chainable<void>;

    /** @deprecated Use tomSelectGetSelected */
    select2GetSelected(selector: string): Chainable<JQuery<HTMLElement>>;

    /** @deprecated Use tomSelectIsInitialized */
    select2HasTheme(selector: string): Chainable<void>;

    // ---------------------------------------------------------------
    // Quill editor commands (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Type text into a Quill editor (contenteditable div) via Quill's setContents API
     * @param editorId - The HTML ID of the Quill editor container (without #)
     * @param text - The text to insert
     */
    typeInQuill(editorId: string, text: string): Chainable<void>;

    /**
     * Get text content from a Quill editor
     * @param editorId - The HTML ID of the Quill editor container (without #)
     */
    getQuillText(editorId: string): Chainable<string>;

    /**
     * Clear content from a Quill editor
     * @param editorId - The HTML ID of the Quill editor container (without #)
     */
    clearQuill(editorId: string): Chainable<void>;

    // ---------------------------------------------------------------
    // Test-data cleanup helpers (cypress/support/api-commands.js) and the
    // row-count drift guard (cypress/support/e2e.js) — issue #9769
    // ---------------------------------------------------------------

    /**
     * Deactivate then delete each event id, ignoring ids that are already
     * gone. Use from an after() hook so a spec removes the events it created
     * (#9769). Deleting an event cascades its calendar_events, event_attend
     * and event_audience rows. Any response other than success or 404 fails
     * the hook, and each id is re-read afterwards to prove it is gone.
     * @param eventIds - Event ids to remove
     */
    cleanupEvents(eventIds: Array<number | string>): Chainable<void>;

    /**
     * Delete each note id, ignoring ids that are already gone (#9769).
     * DELETE /api/note/{id} writes a `delete-note` audit row, so this takes
     * the spec's content off the timeline but does not restore the row count —
     * pair it with cy.allowRowDrift("note_nte", …). Each id is re-read
     * afterwards to prove it is gone.
     * @param noteIds - Note ids to remove
     */
    cleanupNotes(noteIds: Array<number | string>): Chainable<void>;

    /**
     * Declare that this spec file cannot fully restore `table`, so the
     * row-count drift guard in cypress/support/e2e.js tolerates up to
     * `maxDelta` extra rows. Call it from the spec's own before() hook.
     * @param table - Guarded table name, e.g. "note_nte"
     * @param maxDelta - Maximum number of rows the spec may leave behind
     * @param reason - Why the rows cannot be removed (required)
     */
    allowRowDrift(table: string, maxDelta: number, reason: string): Chainable<void>;

    /**
     * Delete each person id, ignoring ids that are already gone (#9769).
     * Each id is re-read afterwards to prove it is gone.
     * @param personIds - Person ids to remove
     */
    cleanupPeople(personIds: Array<number | string>): Chainable<void>;

    /**
     * Delete each family id together with its members, ignoring ids that are
     * already gone (#9769). Each id is re-read afterwards to prove it is gone.
     * @param familyIds - Family ids to remove
     */
    cleanupFamilies(familyIds: Array<number | string>): Chainable<void>;

    /**
     * Delete people a spec imported, with the family the import gave each of them.
     * Only for people imported into families of their own, never into a seeded family.
     * @param personIds - Person ids to remove
     */
    cleanupImportedPeople(personIds: Array<number | string>): Chainable<void>;

    /**
     * Read the person id out of the current /people/view/{id} URL and push it
     * onto `collector` for an after() hook to clean up (#9769).
     * @param collector - Array the id is appended to
     */
    trackPersonFromUrl(collector: number[]): Chainable<number | null>;

    // ---------------------------------------------------------------
    // Misc UI commands (cypress/support/ui-commands.js)
    // ---------------------------------------------------------------

    /**
     * Set a Bootstrap Datepicker value by typing and blurring to trigger the change event
     * @param selector - The CSS selector for the datepicker input
     * @param dateString - The date string in MM/DD/YYYY format
     */
    setDatePickerValue(selector: string, dateString: string): Chainable<void>;

    /**
     * Wait for ChurchCRM locales (i18next) to be fully loaded
     * @param timeout - Maximum time to wait in milliseconds (default: 10000)
     */
    waitForLocales(timeout?: number): Chainable<void>;

    /** Runs a shell command from the repository root; throws on a non-zero exit unless failOnNonZeroExit is false. */
    shell(command: string, options?: { failOnNonZeroExit?: boolean }): Chainable<{ code: number; stdout: string; stderr: string }>;

    // ---------------------------------------------------------------
    // Database commands (cypress/support/api-commands.js)
    // ---------------------------------------------------------------

    /**
     * Run a SQL statement against the test database through the node-side
     * `db:query` task (mysql2). Used to assert schema guarantees that have no
     * HTTP surface — UNIQUE keys, foreign keys, ON DELETE rules, enum domains.
     *
     * Resolves with `{ rows, error }`: driver errors are RETURNED, not thrown,
     * so a spec can assert that a write was rejected.
     *
     * @param sql - SQL statement, with `?` placeholders for params
     * @param params - Values bound to the `?` placeholders
     * @param options - `fixture`: the cypress/support file making the call, approved in cypress/db-access.json; `charset`: the connection's collation, such as `cp1251_general_ci` (default utf8mb4)
     */
    dbQuery(
      sql: string,
      params?: unknown[],
      options?: { fixture?: string | null; charset?: string }
    ): Chainable<{
      rows: any;
      error: { code: string; errno: number; sqlState: string; message: string } | null;
    }>;

    /**
     * End a sign-in throttle window now (cypress/support/sign-in-throttle.js).
     * @param bucket - RateLimiter bucket, e.g. "signin.lockout" or "signin.ip"
     * @param key - One key in the bucket (a user id for "signin.lockout"); all keys when omitted
     */
    expireSignInThrottle(bucket: string, key?: string | number | null): Chainable<void>;

    /**
     * End the grace of the tokens a person's remembered devices replaced
     * (cypress/support/remembered-device.js).
     * @param personId - The person whose devices' replaced tokens are past their grace
     */
    endDeviceTokenGrace(personId: number): Chainable<void>;

    /** The person's person_device_pdv rows, oldest first (cypress/support/remembered-device.js). */
    rememberedDevices(personId: number): Chainable<Array<Record<string, unknown>>>;

    /** The person_device_token_pdt rows of the person's devices, oldest replacement first. */
    replacedDeviceTokens(personId: number): Chainable<Array<Record<string, unknown>>>;

    /**
     * Wait for a toast notification with specific text
     * Ensures locales are loaded first (for i18next translations) and verifies notification content
     * @param expectedText - The text to find in the notification
     * @param options - Optional config { timeout: 5000 }
     */
    waitForNotification(expectedText: string, options?: { timeout?: number }): Chainable<void>;
  }

  /** Value previously loaded with cy.rememberTestEnv(). */
  function testEnv(key: string): unknown;

  /** Mailpit base URL of the stack under test, without a trailing slash. */
  function mailpitUrl(): string;
}
