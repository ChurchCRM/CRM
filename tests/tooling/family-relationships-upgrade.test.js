const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const src = path.join(__dirname, '..', '..', 'src');
const steps = Object.values(JSON.parse(fs.readFileSync(path.join(src, 'mysql', 'upgrade.json'), 'utf8')));
const finalVersion = steps.at(-1).dbVersion;
const CREATES_TABLE = /CREATE TABLE IF NOT EXISTS `family_relationship_famrel`/;

const scriptsFrom = (version) => {
    const scripts = [];
    for (let step = steps.find((s) => s.versions.includes(version)); step; step = steps.find((s) => s.versions.includes(step.dbVersion))) {
        scripts.push(...step.scripts);
    }
    return scripts;
};

const creators = (version) => scriptsFrom(version).filter((script) => CREATES_TABLE.test(fs.readFileSync(path.join(src, script), 'utf8')));

test('a database already on the 7.9.0 or 7.9.1 release creates family_relationship_famrel', () => {
    for (const version of ['7.9.0', '7.9.1']) {
        assert.ok(creators(version).length > 0, `the upgrade path from ${version} to ${finalVersion} never creates family_relationship_famrel`);
    }
});

test('every database before 7.9.0 creates family_relationship_famrel on its way to the current release', () => {
    for (const version of ['7.8.8', '7.8.0', '6.0.0', '5.17.0']) {
        assert.ok(creators(version).length > 0, `the upgrade path from ${version} never creates family_relationship_famrel`);
    }
});

test('an upgraded database gains the next-of-kin columns on family_relationship_famrel', () => {
    const sql = scriptsFrom('7.9.2')
        .map((script) => fs.readFileSync(path.join(src, script), 'utf8'))
        .join('\n');
    assert.match(sql, /ADD COLUMN `famrel_NextOfKin`/);
    assert.match(sql, /ADD COLUMN `famrel_ReverseNextOfKin`/);
});

test('every family_relationship_famrel script is safe to run after another one created the table', () => {
    const scripts = scriptsFrom('7.8.8').filter((script) => /family_relationship_famrel/.test(fs.readFileSync(path.join(src, script), 'utf8')));
    for (const script of scripts) {
        const sql = fs.readFileSync(path.join(src, script), 'utf8');
        assert.doesNotMatch(sql, /CREATE TABLE `family_relationship_famrel`/, `${script} creates the table without IF NOT EXISTS`);
    }
});
