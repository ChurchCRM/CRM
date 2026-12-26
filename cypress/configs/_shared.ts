// Shared node event setup used by multiple Cypress configs

/**
 * Node-side database tasks.
 *
 * Cypress runs specs in a browser, so a spec cannot open a MySQL socket itself.
 * Schema-level guarantees — UNIQUE keys, foreign keys and their ON DELETE
 * rules, enum domains — have no HTTP surface to assert against, so #9705 (the
 * Volunteer v2 schema) needs a way to talk to the database directly.
 *
 * `mysql2` is already a devDependency (it is pulled in by the tooling), so this
 * adds no dependency. The task deliberately **returns** driver errors instead of
 * throwing: a rejected task fails the whole test, and asserting that a write is
 * rejected (ER_DUP_ENTRY, ER_NO_REFERENCED_ROW_2, ...) is the entire point.
 *
 * Connection defaults mirror docker/.env, which CI exports as real environment
 * variables; DATABASE_PORT lets an isolated stack publish MySQL on another port.
 */
// A connection failure (DB down, wrong port or credentials) deliberately
// THROWS rather than being returned as data: it is an infrastructure fault
// that must fail the run loudly, not something a spec should assert on.
// Only driver errors from the statement itself are returned by the tasks.
//
// The port must match the stack the specs run against: 3306 for the
// default and ci-root stacks, DATABASE_SUBDIR_PORT (3307) for ci-subdir —
// the workflows export DATABASE_PORT accordingly, and an isolated local
// stack on another port must export it too.
async function openDbConnection(multipleStatements: boolean, charset?: string) {
  const mysql = require('mysql2/promise');
  return mysql.createConnection({
    host: process.env.DATABASE_HOST || '127.0.0.1',
    port: Number(process.env.DATABASE_PORT || 3306),
    user: process.env.MYSQL_USER || 'churchcrm',
    password: process.env.MYSQL_PASSWORD || 'changeme',
    database: process.env.MYSQL_DATABASE || 'churchcrm',
    multipleStatements,
    dateStrings: true,
    ...(charset ? { charset } : {})
  });
}

function driverError(err: any) {
  return {
    code: err.code || null,
    errno: err.errno || null,
    sqlState: err.sqlState || null,
    message: err.message || String(err)
  };
}

const FAMILY_ID_TOKEN = 'FAMILY_ID';

/**
 * True when a statement that locks the given family_fam row is running on
 * another connection. While this connection holds that row FOR UPDATE, such
 * a statement can only be waiting on it.
 */
function locksHeldFamilyRow(queryText: string | null, familyId: number): boolean {
  const text = queryText || '';
  const onRow = new RegExp('\\bfamily_fam\\b[\\s\\S]*\\bfam_ID\\s*=\\s*[\'"]?' + familyId + '(?!\\d)', 'i');
  return onRow.test(text) && /\b(?:FOR\s+UPDATE|FOR\s+SHARE|LOCK\s+IN\s+SHARE\s+MODE)\b/i.test(text);
}

/**
 * True when another connection is waiting on the family_fam row this
 * connection holds. The lock tables need PROCESS, which the app user lacks;
 * PROCESSLIST still shows the app's own sessions because they use the same
 * user. This connection's polling query is excluded, so it never counts itself.
 */
async function familyRowLockIsWaitedOn(connection: any, familyId: number): Promise<boolean> {
  // A prepared statement often leaves trx_query empty, so a lock on the row
  // counts too. INNODB_LOCKS is MariaDB; a server without it falls through.
  try {
    const [trx] = await connection.query(
      "SELECT trx_query AS queryText FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT' AND trx_mysql_thread_id <> CONNECTION_ID()",
    );
    const waiting = trx as { queryText: string | null }[];
    if (waiting.some((row) => locksHeldFamilyRow(row.queryText, familyId))) {
      return true;
    }
    if (waiting.length > 0) {
      const [locks] = await connection.query(
        "SELECT r.lock_table AS lockTable, r.lock_data AS lockData FROM information_schema.INNODB_TRX t " +
        "JOIN information_schema.INNODB_LOCKS r ON r.lock_id = t.trx_requested_lock_id " +
        "WHERE t.trx_state = 'LOCK WAIT' AND t.trx_mysql_thread_id <> CONNECTION_ID()",
      );
      if ((locks as { lockTable: string | null; lockData: string | null }[]).some(
        (row) => (row.lockTable || '').includes('family_fam') && String(row.lockData ?? '').trim() === String(familyId),
      )) {
        return true;
      }
    }
  } catch {
    // The lock tables are absent, or this user cannot read them.
  }
  try {
    const [procs] = await connection.query(
      "SELECT INFO AS queryText FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = 'Query' AND INFO LIKE '%family_fam%'",
    );
    return (procs as { queryText: string | null }[]).some((row) => locksHeldFamilyRow(row.queryText, familyId));
  } catch {
    return false;
  }
}

/**
 * True when a statement is a buyer number write on this fundraiser: the lock on
 * its fundraiser_fr row or a paddlenum_pn insert into it. pdo_mysql emulates
 * prepares, so PROCESSLIST shows the literal values (`fr_ID=8`,
 * `VALUES (NULL, 8, 5, 3)`), and the fundraiser id keeps another spec's writes on
 * the shared shard database out of the count.
 */
function isPaddleWriteFor(queryText: string | null, fundraiserId: number): boolean {
  const text = queryText || '';
  const lock = new RegExp(`\\bfundraiser_fr\\b[\\s\\S]*\\bfr_ID\\s*=\\s*['"]?${fundraiserId}\\b[\\s\\S]*\\b(?:FOR\\s+UPDATE|FOR\\s+SHARE|LOCK\\s+IN\\s+SHARE\\s+MODE)\\b`, 'i');
  if (lock.test(text)) {
    return true;
  }
  const insert = /\bINSERT\s+INTO\s+`?paddlenum_pn`?\s*\(([^)]*)\)\s*VALUES\s*\(([^)]*)\)/i.exec(text);
  if (!insert) {
    return false;
  }
  const columns = insert[1].split(',').map((column) => column.replace(/`/g, '').trim().toLowerCase());
  const values = insert[2].split(',').map((value) => value.replace(/['"]/g, '').trim());
  return values[columns.indexOf('pn_fr_id')] === String(fundraiserId);
}

/**
 * Waits until `count` other sessions are stuck in a buyer number write on the
 * fundraiser. These statements finish at once unless they wait on a lock, so a
 * running one is a waiting one. PROCESSLIST shows the app's sessions because
 * they use the same database user.
 */
async function waitForPaddleWriters(connection: any, fundraiserId: number, count: number, finished: () => boolean): Promise<boolean> {
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline && !finished()) {
    const [rows] = await connection.query(
      'SELECT INFO AS queryText FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO IS NOT NULL',
    );
    const waiting = (rows as { queryText: string }[]).filter((row) => isPaddleWriteFor(row.queryText, fundraiserId));
    if (waiting.length >= count) {
      return true;
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
  return false;
}

/**
 * Waits until another session is in a sale's locking read of this fundraiser's buyer
 * numbers. The read finishes at once unless a buyer number change holds the row.
 */
async function waitForSaleBuyerCheck(connection: any, fundraiserId: number, finished: () => boolean): Promise<boolean> {
  const check = new RegExp(`\\bpaddlenum_pn\\b[\\s\\S]*\\bpn_fr_ID\\s*=\\s*['"]?${fundraiserId}\\b[\\s\\S]*\\b(?:FOR\\s+SHARE|LOCK\\s+IN\\s+SHARE\\s+MODE)\\b`, 'i');
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline && !finished()) {
    const [rows] = await connection.query(
      'SELECT INFO AS queryText FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO IS NOT NULL',
    );
    if ((rows as { queryText: string }[]).some((row) => check.test(row.queryText))) {
      return true;
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
  return false;
}

/** Posts a fundraiser form and follows its redirect in the same session, where the flash message shows. */
async function postFundraiserForm(url: string, apiKey: string, body: Record<string, string>) {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'x-api-key': apiKey, 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(body).toString(),
    redirect: 'manual',
  });
  const location = response.headers.get('location') || '';
  const cookie = response.headers.getSetCookie().map((line) => line.split(';')[0]).join('; ');
  const page = location === ''
    ? await response.text()
    : await fetch(new URL(location, url), { headers: { 'x-api-key': apiKey, Cookie: cookie } }).then((next) => next.text());
  return { status: response.status, location, page };
}

async function closeDbConnection(connection: any) {
  // A rejected await inside finally would replace the value returned
  // above, so never let end() reject; destroy() cannot.
  try {
    await connection.end();
  } catch {
    connection.destroy();
  }
}

/**
 * Who may use the database tasks: cypress/db-access.json, the same list
 * `npm run lint` checks (#10377). A spec runs SQL only while the list approves
 * it or keeps it on the baseline; a fixture in cypress/support/ names its own
 * approved file. Only an approved schema spec changes the schema or runs an
 * upgrade block. A refusal throws, so it fails the test instead of reading as
 * a driver error a spec could assert on.
 */
const SCHEMA_CHANGE = /^\s*(?:CREATE|ALTER|DROP|TRUNCATE|RENAME|GRANT|REVOKE)\b|^\s*SET\s+GLOBAL\b/i;

let currentSpec: string | null = null;

/**
 * Lists the tests that failed and then passed on retry, so test-summary can
 * show them: the retry keeps the run green, the list keeps the flake visible.
 * CI only, next to the JUnit reports.
 */
export function recordFlakyTests(on: (event: 'after:spec', handler: (spec: { relative: string }, results: any) => void) => void) {
  on('after:spec', (spec, results) => {
    const flaky = (results?.tests || [])
      .filter((test: any) => test.state === 'passed' && (test.attempts || []).some((attempt: any) => attempt.state === 'failed'))
      .map((test: any) => JSON.stringify({ spec: spec.relative, test: test.title.join(' › ') }));
    if (!process.env.CI || !flaky.length) {
      return;
    }
    const fs = require('fs');
    const path = require('path');
    const dir = path.resolve(__dirname, '../reports');
    fs.mkdirSync(dir, { recursive: true });
    fs.appendFileSync(path.join(dir, 'flaky.jsonl'), flaky.join('\n') + '\n');
  });
}

/**
 * Records which spec is running, so a task knows who called it, and ends the
 * public registration rate-limit window: every spec posts from one address, so
 * the registrations of earlier specs would otherwise throttle later ones.
 */
export function trackCurrentSpec(on: (event: 'before:spec', handler: (spec: { relative: string }) => Promise<void>) => void) {
  on('before:spec', async (spec) => {
    currentSpec = spec.relative.split('\\').join('/');
    const connection = await openDbConnection(false);
    try {
      await connection.query("DELETE FROM rate_limit_rlm WHERE rlm_Bucket = 'public-register.ip'");
    } finally {
      await closeDbConnection(connection);
    }
  });
}

function databaseAccess() {
  const fs = require('fs');
  const path = require('path');
  return JSON.parse(fs.readFileSync(path.resolve(__dirname, '../db-access.json'), 'utf8'));
}

function refuseUnlisted({ spec, fixture, sql, upgradeBlock = false }: { spec?: string | null; fixture?: string | null; sql?: string; upgradeBlock?: boolean }) {
  const caller = currentSpec || spec || null;
  const { approved = {}, baseline = {} } = databaseAccess();
  const changesSchema = upgradeBlock || (sql !== undefined && SCHEMA_CHANGE.test(sql));
  let problem: string | null = null;
  if (fixture) {
    if (!fixture.startsWith('cypress/support/') || approved[fixture]?.kind !== 'fixture') {
      problem = `${fixture} is not a support fixture approved in cypress/db-access.json`;
    } else if (changesSchema) {
      problem = `the support fixture ${fixture} may not change the schema`;
    }
  } else if (caller === null) {
    problem = 'no spec is running, so the caller is unknown (the config needs trackCurrentSpec and experimentalInteractiveRunEvents)';
  } else if (changesSchema) {
    if (approved[caller]?.kind !== 'schema') {
      problem = `${caller} is not an approved schema spec, so it may not change the schema or run an upgrade block`;
    }
  } else if (!approved[caller] && !(baseline[caller] > 0)) {
    problem = `cypress/db-access.json neither approves ${caller} nor keeps it on the baseline`;
  }
  if (problem !== null) {
    throw new Error(`Database access refused (#10377): ${problem}. See .agents/skills/churchcrm/cypress-testing.md "Database access".`);
  }
}

// Held between steps of a spec, so it cannot use a per-query connection.
let rebuildPause: any = null;

// Must match SchemaRebuildLock in PHP: 'churchcrm-rebuild-' plus sha1(database) hex.
function rebuildLockName(): string {
  const { createHash } = require('crypto');
  const database = process.env.MYSQL_DATABASE || 'churchcrm';
  return 'churchcrm-rebuild-' + createHash('sha1').update(database).digest('hex').slice(0, 40);
}

async function openRebuildPause() {
  await rebuildTasks['rebuild:resume']();
  rebuildPause = await openDbConnection(false);
  return rebuildPause;
}

/** Pauses a database rebuild so a spec can request pages while it is in flight. Changes no data. */
export const rebuildTasks = {
  /** The next reset or restore stops when it reaches DROP TABLE config_cfg. */
  async 'rebuild:stall'() {
    const connection = await openRebuildPause();
    await connection.query('START TRANSACTION');
    await connection.query('SELECT 1 FROM config_cfg LIMIT 1');
    return null;
  },
  async 'rebuild:waitUntilStarted'() {
    for (let attempt = 0; attempt < 300; attempt++) {
      const [rows] = await rebuildPause.query('SELECT IS_USED_LOCK(?) AS holder', [rebuildLockName()]);
      if (rows[0].holder !== null) {
        return null;
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error('rebuild:waitUntilStarted: no request took the rebuild lock within 30 seconds');
  },
  /** Stands in for a rebuild that is running. */
  async 'rebuild:hold'() {
    const connection = await openRebuildPause();
    // GET_LOCK waits out the timeout: a rebuild still draining from an
    // earlier step (on MySQL the install after Start Fresh runs seconds
    // past the end of its spec) is not this task's lock to take, but it is
    // finished long before the timeout. Only a rebuild genuinely still
    // running after the wait fails the hold.
    const [rows] = await connection.query('SELECT GET_LOCK(?, 30) AS taken', [rebuildLockName()]);
    if (Number(rows[0].taken) !== 1) {
      throw new Error('rebuild:hold: another request still holds the rebuild lock after 30 seconds');
    }
    return null;
  },
  /** Closing the connection ends its transaction and frees its lock. */
  async 'rebuild:resume'() {
    if (rebuildPause) {
      const connection = rebuildPause;
      rebuildPause = null;
      await closeDbConnection(connection);
    }
    return null;
  }
};

export const dbTasks = {
  async 'passwordReset:race'({ url, password }: { url: string; password: string }) {
    const sessions = await Promise.all([0, 1].map(async () => {
      const response = await fetch(url);
      const html = await response.text();
      const csrf = html.match(/name="csrf_token" value="([^"]+)"/);
      const cookie = response.headers.getSetCookie().map((value) => value.split(';')[0]).join('; ');
      if (!csrf || !cookie) {
        const snippet = html.replace(/\s+/g, ' ').slice(0, 200);
        throw new Error(
          `Password reset confirmation did not establish a CSRF session\n` +
          `  url: ${url}\n` +
          `  status: ${response.status}\n` +
          `  body: ${snippet || '(empty)'}`,
        );
      }
      return { cookie, csrf: csrf[1] };
    }));
    return Promise.all(sessions.map(async ({ cookie, csrf }) => {
      const response = await fetch(url, {
        method: 'POST',
        headers: { Cookie: cookie, 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ csrf_token: csrf, password, passwordConfirmation: password }),
      });
      if (!response.ok) {
        throw new Error(`Password reset POST returned HTTP ${response.status} for ${url}`);
      }
      return response.text();
    }));
  },
  /**
   * Sends every edit while another connection holds the group's rows, then lets go,
   * so the edits contend for the group instead of running one after the other.
   */
  async 'pledgeGroup:concurrentEdits'({ groupKey, url, apiKey, bodies }: { groupKey: string; url: string; apiKey: string; bodies: object[] }) {
    const connection = await openDbConnection(false);
    try {
      await connection.query('START TRANSACTION');
      await connection.query('SELECT plg_plgID FROM pledge_plg WHERE plg_GroupKey = ? FOR UPDATE', [groupKey]);
      const responses = bodies.map((body) => fetch(url, {
        method: 'PUT',
        headers: { 'x-api-key': apiKey, 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
      }).then((response) => response.status));
      await new Promise((resolve) => setTimeout(resolve, 2000));
      await connection.query('COMMIT');
      return await Promise.all(responses);
    } finally {
      await closeDbConnection(connection);
    }
  },
  /**
   * Holds the index gap the new group keys fall into while every create is sent,
   * then lets go, so each create has locked that gap before any of them inserts.
   */
  async 'pledgeGroup:concurrentCreates'({ groupKeys, url, apiKey, bodies }: { groupKeys: string[]; url: string; apiKey: string; bodies: object[] }) {
    const connection = await openDbConnection(false);
    try {
      await connection.query('START TRANSACTION');
      await connection.query('SELECT plg_plgID FROM pledge_plg WHERE plg_GroupKey IN (?) FOR UPDATE', [groupKeys]);
      const responses = bodies.map((body) => fetch(url, {
        method: 'POST',
        headers: { 'x-api-key': apiKey, 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
      }).then(async (response) => ({ status: response.status, body: await response.text() })));
      await new Promise((resolve) => setTimeout(resolve, 2000));
      await connection.query('COMMIT');
      return await Promise.all(responses);
    } finally {
      await closeDbConnection(connection);
    }
  },
  /**
   * Holds the fundraiser's row until every buyer number write is waiting on a
   * lock, then lets go, so the writes contend for the same numbers.
   */
  async 'fundraiser:paddleWritesTogether'({ fundraiserId, apiKey, requests }: { fundraiserId: number; apiKey: string; requests: { url: string; body: Record<string, string> }[] }) {
    const connection = await openDbConnection(false);
    try {
      await connection.query('START TRANSACTION');
      await connection.query('SELECT fr_ID FROM fundraiser_fr WHERE fr_ID = ? FOR UPDATE', [fundraiserId]);
      const settled = { count: 0 };
      const responses = requests.map(({ url, body }) =>
        postFundraiserForm(url, apiKey, body).finally(() => {
          settled.count++;
        }),
      );
      const waiting = await waitForPaddleWriters(connection, fundraiserId, requests.length, () => settled.count > 0);
      await connection.query('COMMIT');
      const results = await Promise.all(responses);
      if (!waiting) {
        throw new Error(`fundraiser:paddleWritesTogether: not every write waited on the fundraiser lock\n${JSON.stringify(results.map(({ status, location }) => ({ status, location })))}`);
      }
      return results;
    } finally {
      await closeDbConnection(connection);
    }
  },
  /**
   * Writes a buyer number from a connection that takes no fundraiser lock and
   * checks no foreign key, holds it uncommitted while the save runs, then commits.
   */
  async 'fundraiser:paddleWrittenDuringSave'({ fundraiserId, number, personId, apiKey, request }: { fundraiserId: number; number: number; personId: number; apiKey: string; request: { url: string; body: Record<string, string> } }) {
    const connection = await openDbConnection(false);
    try {
      await connection.query('SET SESSION FOREIGN_KEY_CHECKS = 0');
      await connection.query('START TRANSACTION');
      await connection.query('INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (?, ?, ?)', [fundraiserId, number, personId]);
      let done = false;
      const response = postFundraiserForm(request.url, apiKey, request.body).finally(() => {
        done = true;
      });
      const waited = await waitForPaddleWriters(connection, fundraiserId, 1, () => done);
      await connection.query('COMMIT');
      return { waited, ...(await response) };
    } finally {
      await closeDbConnection(connection);
    }
  },
  /**
   * Removes a buyer number, or reassigns it to `reassignTo`, from a connection that takes
   * no fundraiser lock, holds the change uncommitted while the sale runs, then commits.
   */
  async 'fundraiser:paddleChangedDuringSale'({ fundraiserId, paddleId, reassignTo, apiKey, request }: { fundraiserId: number; paddleId: number; reassignTo?: number; apiKey: string; request: { url: string; body: Record<string, string> } }) {
    const connection = await openDbConnection(false);
    try {
      await connection.query('START TRANSACTION');
      if (reassignTo === undefined) {
        await connection.query('DELETE FROM paddlenum_pn WHERE pn_ID = ? AND pn_fr_ID = ?', [paddleId, fundraiserId]);
      } else {
        await connection.query('UPDATE paddlenum_pn SET pn_per_ID = ? WHERE pn_ID = ? AND pn_fr_ID = ?', [reassignTo, paddleId, fundraiserId]);
      }
      let done = false;
      const response = postFundraiserForm(request.url, apiKey, request.body).finally(() => {
        done = true;
      });
      const waited = await waitForSaleBuyerCheck(connection, fundraiserId, () => done);
      await connection.query('COMMIT');
      return { waited, ...(await response) };
    } finally {
      await closeDbConnection(connection);
    }
  },
  /**
   * Inserts a family, holds its row, and deletes that row once the request is
   * waiting on the lock, so the write sees the family disappear under it.
   * `url` and `body` contain the token FAMILY_ID, replaced with the new id.
   */
  async 'familyRow:deleteWhileRequestWaits'({ url, method, headers, body }: { url: string; method: string; headers: Record<string, string>; body: string }) {
    if (!url.includes(FAMILY_ID_TOKEN) && !body.includes(FAMILY_ID_TOKEN)) {
      throw new Error('familyRow:deleteWhileRequestWaits: url or body must contain FAMILY_ID');
    }
    const connection = await openDbConnection(false);
    let familyId = 0;
    try {
      const [inserted] = await connection.query(
        'INSERT INTO family_fam (fam_Name, fam_DateEntered) VALUES (?, NOW())',
        [`LockTarget${Date.now()}`],
      );
      familyId = Number(inserted.insertId);
      const familyUrl = url.replaceAll(FAMILY_ID_TOKEN, String(familyId));
      const familyBody = body.replaceAll(FAMILY_ID_TOKEN, String(familyId));
      await connection.query('START TRANSACTION');
      await connection.query('SELECT fam_ID FROM family_fam WHERE fam_ID = ? FOR UPDATE', [familyId]);
      let settled: { status: number; body: string } | null = null;
      const pending = fetch(familyUrl, { method, headers, body: familyBody, redirect: 'manual' })
        .then(async (response) => {
          settled = { status: response.status, body: await response.text() };
          return settled;
        });
      const deadline = Date.now() + 10000;
      let waited = false;
      while (settled === null && Date.now() < deadline) {
        if (await familyRowLockIsWaitedOn(connection, familyId)) {
          waited = true;
          break;
        }
        await new Promise((resolve) => setTimeout(resolve, 50));
      }
      // Elapsed time proves nothing: a request still running at the deadline
      // may be slow rather than waiting. Only an observed waiter on this row counts.
      const pendingAtDeadline = settled === null;
      // Delete before releasing the lock so a request that never reached the
      // family lock cannot commit people or gifts onto this row either.
      await connection.query('DELETE FROM family_fam WHERE fam_ID = ?', [familyId]);
      await connection.query('COMMIT');
      const result = await pending;
      if (!waited) {
        const snippet = result.body.replace(/\s+/g, ' ').slice(0, 200);
        throw new Error(
          `familyRow:deleteWhileRequestWaits: the write did not wait on the family row\n` +
          (pendingAtDeadline ? '  still running after 10 s with no waiter seen on the row\n' : '  finished without waiting on the row\n') +
          `  url: ${familyUrl}\n` +
          `  familyId: ${familyId}\n` +
          `  status: ${result.status}\n` +
          `  body: ${snippet || '(empty)'}`,
        );
      }
      return result;
    } finally {
      if (familyId > 0) {
        try {
          await connection.query('ROLLBACK');
        } catch {
          // The delete already committed, or the connection is closing.
        }
        try {
          await connection.query('UPDATE person_per SET per_fam_ID = NULL WHERE per_fam_ID = ?', [familyId]);
          await connection.query('DELETE FROM note_nte WHERE nte_fam_ID = ?', [familyId]);
          await connection.query('DELETE FROM family_custom WHERE fam_ID = ?', [familyId]);
          await connection.query('DELETE FROM pledge_plg WHERE plg_FamID = ?', [familyId]);
          await connection.query('DELETE FROM family_fam WHERE fam_ID = ?', [familyId]);
        } catch {
          // The row is already gone. A leftover is reported by the row-count guard.
        }
      }
      await closeDbConnection(connection);
    }
  },
  async 'db:query'({ sql, params, spec = null, fixture = null, charset }: { sql: string; params?: unknown[]; spec?: string | null; fixture?: string | null; charset?: string }) {
    refuseUnlisted({ spec, fixture, sql });
    const connection = await openDbConnection(false, charset);
    try {
      const [rows] = await connection.query(sql, params || []);
      return { rows, error: null };
    } catch (err: any) {
      return { rows: null, error: driverError(err) };
    } finally {
      await closeDbConnection(connection);
    }
  },

  /**
   * Runs one block of a shipped upgrade script, the text between the lines
   * `-- BEGIN: <block>` and `-- END: <block>`, so a migration spec tests the
   * SQL an upgrade actually runs rather than a copy of it.
   */
  async 'db:upgradeBlock'({ script, block }: { script: string; block: string }) {
    refuseUnlisted({ upgradeBlock: true });
    const fs = require('fs');
    const path = require('path');

    // Cypress starts with cwd = cypress/configs, not the repo root.
    let root = process.cwd();
    while (!fs.existsSync(path.join(root, 'src', 'mysql', 'upgrade')) && path.dirname(root) !== root) {
      root = path.dirname(root);
    }
    const text = fs.readFileSync(path.join(root, 'src', 'mysql', 'upgrade', path.basename(script)), 'utf8');
    const begin = text.indexOf(`-- BEGIN: ${block}`);
    const end = text.indexOf(`-- END: ${block}`, begin);
    if (begin < 0 || end < 0) {
      throw new Error(`db:upgradeBlock: no block "${block}" in ${script}`);
    }

    const connection = await openDbConnection(true);
    try {
      await connection.query(text.slice(begin, end));
      return { error: null };
    } catch (err: any) {
      return { error: driverError(err) };
    } finally {
      await closeDbConnection(connection);
    }
  }
};

/**
 * Read every src/**\/.htaccess on the runner.
 *
 * The CI app directory is bind-mounted into the container, so the files the
 * setup wizard writes are the same files on disk here. The task only reads
 * `.htaccess` under `src/` (vendor excluded) and returns the RewriteBase
 * lines. Used by the new-system install spec (#10563).
 */
export const htaccessTasks = {
  'htaccess:scan'() {
    const fs = require('fs');
    const path = require('path');

    // Cypress starts with cwd = cypress/configs, not the repo root.
    let root = process.cwd();
    for (let i = 0; i < 6; i++) {
      if (fs.existsSync(path.join(root, 'src', '.htaccess'))) {
        break;
      }
      const parent = path.dirname(root);
      if (parent === root) {
        break;
      }
      root = parent;
    }

    const src = path.join(root, 'src');
    if (!fs.existsSync(src)) {
      throw new Error('htaccess:scan could not find src/ from ' + process.cwd());
    }
    const found: { rel: string; hasRewriteEngine: boolean; rewriteBases: string[] }[] = [];

    const walk = (dir: string) => {
      for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.name === 'vendor' || entry.name === 'node_modules') {
          continue;
        }
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
          walk(full);
          continue;
        }
        if (entry.name !== '.htaccess') {
          continue;
        }
        const rel = path.relative(root, full).split(path.sep).join('/');
        if (!rel.startsWith('src/') || rel.split('/').includes('..')) {
          continue;
        }
        const content = fs.readFileSync(full, 'utf8');
        const rewriteBases: string[] = [];
        const re = /^\s*RewriteBase\s+(\S+)\s*$/gm;
        let match: RegExpExecArray | null;
        while ((match = re.exec(content)) !== null) {
          rewriteBases.push(match[1]);
        }
        found.push({
          rel,
          hasRewriteEngine: /RewriteEngine\s+On/i.test(content),
          rewriteBases,
        });
      }
    };

    walk(src);
    found.sort((a, b) => a.rel.localeCompare(b.rel));
    return found;
  }
};

/**
 * Node-side Mailpit tasks.
 *
 * The `test` docker profile runs Mailpit (`docker/docker-compose.yaml`), so a
 * spec can assert what was actually *delivered* — subject, body, headers — and
 * not merely that the application believed it sent something. #9710 needs that:
 * "the drain sent it" and "the message carries a Reply-To pointing at the
 * coordinator" are different claims, and only the second one proves N10/CR6.
 *
 * These are node tasks rather than `cy.request()` for one reason: Mailpit is
 * OPTIONAL. The `ci-root` / `ci-subdir` profiles bring up no mail server at all,
 * and `cy.request()` fails the test outright on a refused connection — there is
 * no `failOnStatusCode` for ECONNREFUSED. A task can catch that and RETURN
 * `{ok: false}`, which lets a spec skip delivery assertions where there is no
 * mail server instead of failing on infrastructure that was never promised.
 * Same rationale as `db:query` returning driver errors instead of throwing.
 *
 * MAILPIT_URL wins; otherwise MAILSERVER_GUI_PORT (which an isolated local
 * stack sets alongside DATABASE_PORT) on localhost; otherwise Mailpit's 8025.
 */
export function mailpitBaseUrl(): string {
  if (process.env.MAILPIT_URL) {
    return process.env.MAILPIT_URL.replace(/\/+$/, '');
  }

  return `http://127.0.0.1:${process.env.MAILSERVER_GUI_PORT || 8025}`;
}

/**
 * Gives specs that call Mailpit with cy.request() the same URL as the mail
 * tasks, read with Cypress.mailpitUrl(). Every config that registers
 * mailTasks calls this.
 */
export function exposeMailpitUrl(config: any) {
  config.expose = { ...config.expose, mailpitUrl: mailpitBaseUrl() };
  return config;
}

async function mailpitFetch(path: string, init?: Record<string, unknown>) {
  // A short timeout keeps "no mail server here" from costing the spec a minute.
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 5000);

  try {
    const response = await fetch(`${mailpitBaseUrl()}${path}`, {
      ...(init || {}),
      signal: controller.signal
    } as any);

    if (!response.ok) {
      return { ok: false, error: `HTTP ${response.status}`, body: null };
    }

    const text = await response.text();
    return { ok: true, error: null, body: text === '' ? null : JSON.parse(text) };
  } catch (err: any) {
    return { ok: false, error: err?.message || String(err), body: null };
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Lists the PHP files under src/ that attach a role-auth middleware to a route,
 * a group or an app, so gate-coverage.spec.js can fail when a gate ships without
 * a gate row or an explicit pending entry. The middleware classes themselves
 * (src/ChurchCRM) and vendor code are not gates.
 */
export const gateCoverageTasks = {
  'gates:wrapperFiles'() {
    const fs = require('fs');
    const path = require('path');

    // Cypress starts with cwd = cypress/configs, not the repo root.
    let root = process.cwd();
    for (let i = 0; i < 6 && !fs.existsSync(path.join(root, 'src', 'api', 'index.php')); i++) {
      const parent = path.dirname(root);
      if (parent === root) {
        break;
      }
      root = parent;
    }
    const src = path.join(root, 'src');
    if (!fs.existsSync(path.join(src, 'api', 'index.php'))) {
      throw new Error('gates:wrapperFiles could not find src/ from ' + process.cwd());
    }

    const pattern = /->add\(\s*(?:new\s+)?\w+RoleAuthMiddleware|roleMiddleware['"]\s*=>\s*\w+RoleAuthMiddleware::class/;
    const found: string[] = [];
    const walk = (dir: string) => {
      for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        const rel = path.relative(root, full).split(path.sep).join('/');
        if (entry.isDirectory()) {
          if (entry.name !== 'vendor' && entry.name !== 'node_modules' && rel !== 'src/ChurchCRM') {
            walk(full);
          }
        } else if (entry.name.endsWith('.php') && pattern.test(fs.readFileSync(full, 'utf8'))) {
          found.push(rel);
        }
      }
    };
    walk(src);

    return found.sort();
  }
};

/**
 * Fake plugin registry for upgrade specs. The Docker webserver reads
 * CHURCHCRM_PLUGIN_FIXTURES (the repo is mounted at /home/ChurchCRM); a
 * registry.json in that directory replaces the remote registry (one approved
 * version per write, like the real registry), and zips for
 * https://fixtures.invalid/<name>.zip are served from it.
 */
export const pluginFixtureTasks = {
  async 'pluginFixtures:write'({ id, version, badSha = false, source }: { id: string; version: string; badSha?: boolean; source?: string }) {
    const archiver = require('archiver');
    const crypto = require('crypto');
    const fs = require('fs');
    const path = require('path');
    const dir = path.resolve(__dirname, '../fixtures/plugin-registry');
    fs.mkdirSync(dir, { recursive: true });

    const plugins = [];
    {
      const zipName = `${id}-${version}.zip`;
      const manifest = {
        id,
        name: 'Upgrade Fixture',
        description: 'Cypress fixture plugin for upgrade tests.',
        version,
        type: 'community',
        minimumCRMVersion: '7.0.0',
        mainClass: 'ChurchCRM\\Plugins\\UpgradeFixture\\UpgradeFixturePlugin',
        dependencies: [],
        settingsUrl: null,
        settings: [],
        menuItems: [],
        hooks: []
      };
      const plugin = `<?php\n\nnamespace ChurchCRM\\Plugins\\UpgradeFixture;\n\nuse ChurchCRM\\Plugin\\AbstractPlugin;\n\nclass UpgradeFixturePlugin extends AbstractPlugin\n{\n    public function getId(): string\n    {\n        return '${id}';\n    }\n\n    public function getName(): string\n    {\n        return 'Upgrade Fixture';\n    }\n\n    public function getDescription(): string\n    {\n        return 'Cypress fixture plugin.';\n    }\n\n    public function boot(): void\n    {\n    }\n}\n`;
      // `source` names a plugin under cypress/fixtures/plugins/ to ship instead of the generated one.
      const sourceDir = source ? path.resolve(__dirname, '../fixtures/plugins', source) : null;
      const files: Array<[string, string | Buffer]> = [];
      if (sourceDir) {
        const sourceManifest = JSON.parse(fs.readFileSync(path.join(sourceDir, 'plugin.json'), 'utf8'));
        Object.assign(manifest, sourceManifest, { id, version });
        const walk = (rel: string): void => {
          for (const entry of fs.readdirSync(path.join(sourceDir, rel), { withFileTypes: true })) {
            const child = rel === '' ? entry.name : `${rel}/${entry.name}`;
            if (entry.isDirectory()) {
              walk(child);
            } else if (child !== 'plugin.json') {
              files.push([child, fs.readFileSync(path.join(sourceDir, child))]);
            }
          }
        };
        walk('');
      } else {
        files.push(['src/UpgradeFixturePlugin.php', plugin]);
      }
      const zipPath = path.join(dir, zipName);
      await new Promise<void>((resolve, reject) => {
        const out = fs.createWriteStream(zipPath);
        const zip = archiver('zip');
        out.on('close', () => resolve());
        zip.on('error', reject);
        zip.pipe(out);
        zip.append(JSON.stringify(manifest, null, 2), { name: `${id}/plugin.json`, date: new Date(0) });
        for (const [name, content] of files) {
          zip.append(content, { name: `${id}/${name}`, date: new Date(0) });
        }
        zip.finalize();
      });
      plugins.push({
        id,
        name: manifest.name,
        version,
        downloadUrl: `https://fixtures.invalid/${zipName}`,
        sha256: badSha ? '0'.repeat(64) : crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex'),
        risk: 'low',
        riskSummary: 'Test fixture.',
        permissions: []
      });
    }
    fs.writeFileSync(path.join(dir, 'registry.json'), JSON.stringify({ plugins }, null, 2));
    return plugins;
  },

  /** Is an upgrade backup still parked for this plugin? */
  'pluginFixtures:backupExists'(id: string) {
    const fs = require('fs');
    const path = require('path');
    return fs.existsSync(path.resolve(__dirname, '../../src/plugins/community/.upgrade-backup', id));
  },

  /** Simulate a crash mid-swap: the live copy is already parked, the new one never arrived. */
  'pluginFixtures:interruptUpgrade'(id: string) {
    const fs = require('fs');
    const path = require('path');
    const community = path.resolve(__dirname, '../../src/plugins/community');
    fs.mkdirSync(path.join(community, '.upgrade-backup'), { recursive: true });
    fs.renameSync(path.join(community, id), path.join(community, '.upgrade-backup', id));
    return null;
  },

  'pluginFixtures:clear'() {
    const fs = require('fs');
    const path = require('path');
    fs.rmSync(path.resolve(__dirname, '../fixtures/plugin-registry'), { recursive: true, force: true });
    return null;
  }
};

/**
 * The install's telemetry milestone record (src/Include/TelemetryMilestones.php),
 * so a spec can prove a test install records, and so sends, no milestone.
 */
/** Runs a shell command from the repository root, behind cy.shell(). */
export const shellTasks = {
  shell({ command, failOnNonZeroExit = true }: { command: string; failOnNonZeroExit?: boolean }) {
    const { spawnSync } = require('child_process');
    const path = require('path');
    const result = spawnSync('sh', ['-c', command], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 60000 });
    const code = result.status ?? 1;
    const { stdout = '', stderr = '' } = result;
    if (code !== 0 && failOnNonZeroExit) {
      throw new Error(`cy.shell failed (exit ${code}): ${command}\n${stderr || stdout}`);
    }
    return { code, stdout, stderr };
  },
};

export const telemetryTasks = {
  'telemetry:milestoneRecord'() {
    const fs = require('fs');
    const path = require('path');
    const file = path.resolve(__dirname, '../../src/Include/TelemetryMilestones.php');
    return fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : null;
  },
};

export const mailTasks = {
  /** Is a Mailpit instance reachable? Never throws — the answer is the point. */
  async 'mail:available'() {
    const result = await mailpitFetch('/api/v1/messages?limit=1');

    return { available: result.ok, url: mailpitBaseUrl(), error: result.error };
  },

  /** Delete every stored message, so a spec can assert on what IT produced. */
  async 'mail:clear'() {
    return await mailpitFetch('/api/v1/messages', { method: 'DELETE' });
  },

  /** Message summaries, newest first. `{ok, body: {messages: [...]}}`. */
  async 'mail:list'({ limit }: { limit?: number } = {}) {
    return await mailpitFetch(`/api/v1/messages?limit=${limit || 100}`);
  },

  /** One message in full — Text, HTML and the ReplyTo header among them. */
  async 'mail:get'({ id }: { id: string }) {
    return await mailpitFetch(`/api/v1/message/${encodeURIComponent(id)}`);
  },

  /** Makes the SMTP server refuse every recipient, or accept them again (Mailpit chaos, MP_ENABLE_CHAOS). */
  async 'mail:refuseRecipients'({ refuse }: { refuse: boolean }) {
    return await mailpitFetch('/api/v1/chaos', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        Sender: { ErrorCode: 451, Probability: 0 },
        Recipient: { ErrorCode: 451, Probability: refuse ? 100 : 0 },
        Authentication: { ErrorCode: 535, Probability: 0 }
      })
    });
  }
};

export function setupCommonNodeEvents(on: any, config: any, extraTasks = {}) {
  // cypress-terminal-report logs printer for CI debugging
  try {
    const installLogsPrinter = require('cypress-terminal-report/src/installLogsPrinter');
    installLogsPrinter(on, {
      outputRoot: 'cypress/logs',
      outputTarget: {
        'cypress-terminal-report.txt': 'txt',
        'cypress-terminal-report.json': 'json'
      },
      printLogsToConsole: 'onFail',
      printLogsToFile: 'always'
    });
  } catch (err) {
    // ignore optional logging integration errors in local environments
  }

  // Every task must be registered in a single on('task', ...) call — a second
  // registration replaces the first rather than merging with it.
  const tasks: Record<string, any> = { ...dbTasks, ...rebuildTasks, ...mailTasks, ...htaccessTasks, ...pluginFixtureTasks, ...gateCoverageTasks, ...shellTasks, ...extraTasks };

  // Register download verification tasks if available
  try {
    const { verifyDownloadTasks } = require('cy-verify-downloads');
    Object.assign(tasks, verifyDownloadTasks);
  } catch (err) {
    // optional dependency may be missing in some environments
  }

  on('task', tasks);
  exposeMailpitUrl(config);

  // Common browser launch options
  on('before:browser:launch', (browser: any, launchOptions: any) => {
    if (browser.name === 'chrome') {
      launchOptions.args.push('--disable-dev-shm-usage');
    }
    return launchOptions;
  });

  return config;
}
