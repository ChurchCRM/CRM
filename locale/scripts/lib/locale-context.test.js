'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');

const { findTermLocations, buildContext, writeContext } = require('./locale-context');

const grep = (fragment) => (fragment.includes('Latest Notes')
    ? 'src/PersonView.php:210: echo gettext("Latest Notes");\nsrc/PersonView.php:210: duplicate hit\nsrc/Notes.php:12: gettext("Latest Notes")\nsrc/Other.php:3: i18next.t("Latest Notes")\nsrc/Fourth.php:4: gettext("Latest Notes")\n'
    : '');

test('findTermLocations returns deduped path:line locations, capped', () => {
    assert.deepEqual(findTermLocations('Latest Notes', grep), ['src/PersonView.php:210', 'src/Notes.php:12', 'src/Other.php:3']);
    assert.deepEqual(findTermLocations('Not in the code', grep), []);
});

test('findTermLocations prefers translation calls and finds placeholder-only terms by quoted form', () => {
    const finishLocs = findTermLocations('Finish');
    assert.ok(finishLocs.some((loc) => loc.startsWith('src/Include/partials/first-walk.php:')));
    assert.ok(!finishLocs.some((loc) => loc.startsWith('src/ChurchCRM/Backup/BackupJob.php:')));

    const bothLocs = findTermLocations('Both');
    assert.ok(bothLocs.some((loc) => loc.startsWith('src/ChurchCRM/dto/SystemConfig.php:')));
    assert.ok(!bothLocs.some((loc) => loc.startsWith('src/ChurchCRM/Portal/PortalAccountPages.php:')));

    const householdLocs = findTermLocations('Household');
    assert.ok(householdLocs.some((loc) => loc.startsWith('src/ChurchCRM/dto/SystemConfig.php:')));
    assert.ok(householdLocs.some((loc) => loc.startsWith('src/ChurchCRM/Service/GivingStatementService.php:')));

    const givenByLocs = findTermLocations('Given by');
    assert.ok(givenByLocs.length > 0);
    assert.ok(givenByLocs.some((loc) => loc.startsWith('src/ChurchCRM/view/FinanceHistoryPresenter.php:') || loc.startsWith('src/finance/views/pledges/editor.php:')));

    const rangeLocs = findTermLocations('%s – %s');
    assert.ok(rangeLocs.some((loc) => loc.startsWith('src/ChurchCRM/Portal/PortalPledgeService.php:')));
});

test('buildContext keeps only terms with locations', () => {
    assert.deepEqual(buildContext(['Latest Notes', 'Not in the code'], grep), {
        'Latest Notes': ['src/PersonView.php:210', 'src/Notes.php:12', 'src/Other.php:3'],
    });
});

test('writeContext writes the file, and removes it when nothing has a location', () => {
    const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'locale-context-')), 'context.json');
    assert.equal(writeContext(file, ['Latest Notes'], grep), 1);
    assert.deepEqual(JSON.parse(fs.readFileSync(file, 'utf8')), {
        'Latest Notes': ['src/PersonView.php:210', 'src/Notes.php:12', 'src/Other.php:3'],
    });
    assert.equal(writeContext(file, ['Not in the code'], grep), 0);
    assert.equal(fs.existsSync(file), false);
});
