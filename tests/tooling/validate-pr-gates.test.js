const assert = require('node:assert/strict');
const { test } = require('node:test');
const { gates, injections, installOnlyChange, orphanedCaptureIds, propelOnlyChange, seedValuesOnlyChange } = require('../../scripts/lint/validate-pr-gates');

test('fails a schema change without an upgrade script and upgrade.json', () => {
    assert.equal(gates(['orm/schema.xml']).fail.length, 1);
    assert.equal(gates(['src/mysql/install/Install.sql', 'src/mysql/upgrade/7.9.0.sql']).fail.length, 1);
    assert.equal(gates(['orm/schema.xml', 'src/mysql/upgrade/7.9.0.sql', 'src/mysql/upgrade.json']).fail.length, 0);
});

test('treats a schema.xml change to Propel-only attributes as no schema change', () => {
    const col = (attrs) => `        <column name="usr_IsOwner" phpName="IsOwner"${attrs} type="BOOLEAN" required="true"/>`;
    assert.equal(propelOnlyChange(['--- a/orm/schema.xml', '+++ b/orm/schema.xml', `-${col('')}`, `+${col(' lazyLoad="true"')}`]), true);
    assert.equal(propelOnlyChange([`-${col('')}`, `+${col('').replace('BOOLEAN', 'INTEGER')}`]), false);
    assert.equal(propelOnlyChange([`+${col('')}`]), false);
    assert.equal(propelOnlyChange([]), false);
});

test('treats new values in existing Install.sql seed rows as no schema change', () => {
    const row = (name, end = ';') => `  (1, 'true', '${name}', 'Operating budget', 1)${end}`;
    const diff = (removed, added) => ['--- a/src/mysql/install/Install.sql', '+++ b/src/mysql/install/Install.sql', ...removed.map((l) => `-${l}`), ...added.map((l) => `+${l}`)];
    assert.equal(seedValuesOnlyChange(diff([row('Pledges')], [row('General Fund')])), true);
    assert.equal(seedValuesOnlyChange(diff([row('Pledges')], [row('General Fund'), "  (2, 'true', 'Missions', '', 2);"])), false);
    assert.equal(seedValuesOnlyChange(diff([row('Pledges')], [row('General Fund').replace('(1,', '(2,')])), false);
    assert.equal(seedValuesOnlyChange(diff([row('Pledges')], [row('General Fund', ',')])), false);
    assert.equal(seedValuesOnlyChange(diff(['  `fun_Name` varchar(30) default NULL,'], ['  `fun_Name` varchar(50) default NULL,'])), false);
    assert.equal(seedValuesOnlyChange(diff([], [row('General Fund')])), false);
    assert.equal(seedValuesOnlyChange([]), false);
});

test('accepts a schema change whose upgrade script upgrade.json already lists', () => {
    const files = ['orm/schema.xml', 'src/mysql/upgrade/7.9.0.sql'];
    assert.equal(gates(files, () => true).fail.length, 0);
    assert.equal(gates(files, () => false).fail.length, 1);
});

test('warns on behavior without a spec and accepts a covering spec', () => {
    assert.equal(gates(['src/people/views/list.php']).warn.some((m) => m.startsWith('Behavior changed')), true);
    assert.equal(gates(['webpack/event-checkin.js', 'cypress/e2e/ui/x.spec.js']).warn.some((m) => m.startsWith('Behavior changed')), false);
    assert.equal(gates(['src/mysql/upgrade/7.9.0.sql']).warn.length, 0);
});

test('requires a Cypress spec for route, page, template and webpack changes', () => {
    const phpTest = 'tests/php/unit/Service/ExampleTest.php';
    for (const file of ['src/people/routes/people.php', 'src/people/views/list.php', 'src/FamilyEditor.php', 'src/v2/templates/a.twig', 'webpack/event-checkin.js']) {
        assert.equal(gates([file, phpTest]).warn.some((m) => m.startsWith('Behavior changed') && m.includes('Cypress spec')), true, file);
        assert.equal(gates([file, 'tests/tooling/a.test.js']).warn.some((m) => m.startsWith('Behavior changed')), true, file);
        assert.equal(gates([file, 'cypress/e2e/ui/x.spec.js']).warn.some((m) => m.startsWith('Behavior changed')), false, file);
    }
});

test('accepts a Cypress spec as coverage for a PHP-only change', () => {
    assert.equal(gates(['src/ChurchCRM/Service/Example.php', 'cypress/e2e/api/x.spec.js']).warn.some((m) => m.startsWith('Behavior changed')), false);
});

test('warns on a workflow without a script test', () => {
    assert.equal(gates(['.github/workflows/a.yml']).warn.some((m) => m.startsWith('Workflow')), true);
    assert.equal(gates(['.github/workflows/a.yml', 'tests/tooling/a.test.js']).warn.some((m) => m.startsWith('Workflow')), false);
});

test('allows install-only foreign keys that name a follow-up and leave tables and columns alone', () => {
    const marker = '+-- install-only: #14521 adds the keys to existing installs';
    const retype = ['-  `plg_FamID` mediumint(9) default NULL,', '+  `plg_FamID` mediumint(9) unsigned default NULL,'];
    const key = '+  CONSTRAINT `fk_plg_family` FOREIGN KEY (`plg_FamID`) REFERENCES `family_fam` (`fam_ID`)';
    assert.equal(installOnlyChange([marker, ...retype, key]), true);
    assert.equal(installOnlyChange([...retype, key]), false);
    assert.equal(installOnlyChange(['+-- install-only: later', ...retype, key]), false);
    assert.equal(installOnlyChange([marker, key, '+  `plg_New` int(11) default NULL,']), false);
    assert.equal(installOnlyChange([marker, retype[0], key]), false);
    assert.equal(installOnlyChange([marker, '+CREATE TABLE `new_table` (']), false);
    const files = ['orm/schema.xml', 'src/mysql/install/Install.sql'];
    assert.equal(gates(files, undefined, true).fail.length, 0);
    assert.equal(gates(files).fail.length, 1);
});

test('recognizes discovered PHP suites as behavior coverage', () => {
    for (const suite of ['unit', 'integration']) {
        assert.equal(gates(['src/ChurchCRM/Service/Example.php', `tests/php/${suite}/Service/ExampleTest.php`]).warn.some((message) => message.startsWith('Behavior changed')), false);
    }
    assert.equal(gates(['src/ChurchCRM/Service/Example.php', 'tests/php/fixtures/example.php']).warn.some((message) => message.startsWith('Behavior changed')), true);
});

test('reminds about the UI pass for skin, webpack and template files', () => {
    ['src/skin/scss/_x.scss', 'webpack/a.js', 'src/v2/templates/a.twig'].forEach((file) =>
        assert.equal(gates([file]).warn.some((m) => m.startsWith('UI files')), true, file),
    );
});

test('flags untrusted context interpolated into a run script', () => {
    const bad = ['steps:', '  - run: |', '      echo "${{ github.event.pull_request.title }}"'].join('\n');
    const inline = '  - run: echo ${{ github.head_ref }}';
    assert.equal(injections(bad).length, 1);
    assert.equal(injections(inline).length, 1);
});

test('accepts env indirection, trusted context and an inject-ok marker', () => {
    const env = ['  - env:', '      TITLE: ${{ github.event.pull_request.title }}', '    run: |', '      echo "$TITLE"'].join('\n');
    const trusted = ['  - run: |', '      echo "${{ github.event.number }} ${{ github.sha }}"'].join('\n');
    const marked = ['  - run: |', '      echo "${{ github.head_ref }}" # inject-ok: validated earlier'].join('\n');
    [env, trusted, marked].forEach((source) => assert.equal(injections(source).length, 0, source));
});

test('fails when a removed id is still a Playwright selector and is no longer rendered', () => {
    const removed = ['-        <div class="card mb-3" id="email-history-card">'];
    const gone = orphanedCaptureIds(removed, () => false, (id) => id === 'email-history-card');
    assert.deepEqual(gone, ['email-history-card']);
    assert.deepEqual(orphanedCaptureIds(removed, () => true, () => true), []);
    assert.deepEqual(orphanedCaptureIds(removed, () => false, () => false), []);
});

test('stops scanning a run block at the next key', () => {
    const source = ['  - run: |', '      echo hi', '    with:', '      title: ${{ github.event.pull_request.title }}'].join('\n');
    assert.equal(injections(source).length, 0);
});
