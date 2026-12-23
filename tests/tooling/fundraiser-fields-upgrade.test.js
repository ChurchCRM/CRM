const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const src = path.join(__dirname, '..', '..', 'src');
const steps = Object.values(JSON.parse(fs.readFileSync(path.join(src, 'mysql', 'upgrade.json'), 'utf8')));
const COLUMNS = ['fr_EndDate', 'fr_Status', 'fr_GoalAmount', 'fr_Type', 'fr_fund_ID'];
const REPEAT = 'mysql/upgrade/7.9.2-fundraiser-fields.sql';

const scriptsFrom = (version) => {
    const scripts = [];
    for (let step = steps.find((s) => s.versions.includes(version)); step; step = steps.find((s) => s.versions.includes(step.dbVersion))) {
        scripts.push(...step.scripts);
    }
    return scripts;
};

test('a database that ran the shipped 7.5.0 or any later release gets the fundraiser columns', () => {
    for (const version of ['7.5.0', '7.6.0', '7.8.8', '7.9.0', '7.9.1']) {
        assert.ok(scriptsFrom(version).some((script) => script.endsWith(REPEAT)), `the upgrade path from ${version} never repeats the fundraiser columns`);
    }
});

test('the repeat script adds each column only when it is missing', () => {
    const sql = fs.readFileSync(path.join(src, REPEAT), 'utf8');
    for (const column of COLUMNS) {
        assert.match(sql, new RegExp(`COLUMN_NAME = '${column}'`), `${column} is added without checking information_schema`);
    }
    assert.equal((sql.match(/ADD COLUMN/g) || []).length, COLUMNS.length);
    assert.doesNotMatch(sql, /^\s*ALTER TABLE/m, 'an ALTER TABLE runs unguarded');
});

test('the back-fills run only when their own column was just created', () => {
    const sql = fs.readFileSync(path.join(src, REPEAT), 'utf8');
    for (const update of sql.match(/'UPDATE[^;]*;/g) || []) {
        assert.match(sql, new RegExp(`IF\\(@_fr_(end|status)_new, ${update.slice(0, 40).replace(/[`()]/g, '\\$&')}`), `${update.slice(0, 60)} is not gated`);
    }
    assert.doesNotMatch(sql, /^\s*UPDATE/m, 'an UPDATE runs on every install');
});
