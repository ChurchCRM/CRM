const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');
const ts = require('typescript');

const source = fs.readFileSync(path.join(__dirname, '../../webpack/common/fc-strict-month.ts'), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText;
const sixWeeks = { start: 0, end: 42 };
const strictMonth = { start: 6, end: 37 };

function tracker() {
    const context = { exports: {} };
    vm.runInNewContext(compiled, context);
    return context.exports.calendarPrintSettings({}, {}, true);
}

test('only an accepted response covering the print range clears its earlier failure', () => {
    const state = tracker();
    state.sourceFetchStarted('staff', sixWeeks).failed();
    assert.equal(state.hasFailedSources(), true);
    const held = state.sourceFetchStarted('staff', sixWeeks);
    state.sourceFetchStarted('staff', strictMonth).loaded();
    assert.equal(state.hasFailedSources(), true);
    held.loaded();
    assert.equal(state.hasFailedSources(), true);
    state.sourceFetchStarted('staff', sixWeeks).loaded();
    assert.equal(state.hasFailedSources(), false);
});

test('a discarded failure cannot reintroduce a failure after a newer accepted success', () => {
    const state = tracker();
    const held = state.sourceFetchStarted('staff', sixWeeks);
    state.sourceFetchStarted('staff', strictMonth).loaded();
    held.failed();
    assert.equal(state.hasFailedSources(), false);
});

test('a discarded success cannot clear a newer failure', () => {
    const state = tracker();
    const held = state.sourceFetchStarted('staff', sixWeeks);
    state.sourceFetchStarted('staff', sixWeeks).failed();
    held.loaded();
    assert.equal(state.hasFailedSources(), true);
});

test('a successful source cannot clear failure of a different source', () => {
    const state = tracker();
    state.sourceFetchStarted('staff', sixWeeks).failed();
    state.sourceFetchStarted('other', sixWeeks).loaded();
    assert.equal(state.hasFailedSources(), true);
    state.sourceRemoved('staff');
    assert.equal(state.hasFailedSources(), false);
});

test('removed-source callbacks cannot alter a subsequently selected source with the same ID', () => {
    const state = tracker();
    const held = state.sourceFetchStarted('staff', sixWeeks);
    state.sourceRemoved('staff');
    state.sourceFetchStarted('staff', strictMonth).failed();
    held.loaded();
    assert.equal(state.hasFailedSources(), true);
    state.sourceRemoved('staff');
    const olderFailure = state.sourceFetchStarted('staff', sixWeeks);
    state.sourceRemoved('staff');
    state.sourceFetchStarted('staff', strictMonth).loaded();
    olderFailure.failed();
    assert.equal(state.hasFailedSources(), false);
});
