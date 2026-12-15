const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const relative = '.github/workflows/locale-generate-terms.yml';
const text = fs.readFileSync(path.join(__dirname, '../..', relative), 'utf8');

function jobs(source) {
    const jobsIndex = source.indexOf('\njobs:\n');
    assert.notEqual(jobsIndex, -1, `${relative} has no jobs block`);
    const jobsText = source.slice(jobsIndex + '\njobs:\n'.length);
    const marks = [...jobsText.matchAll(/^  ([A-Za-z0-9_-]+):\n/gm)];
    const map = {};
    marks.forEach((mark, index) => {
        const end = index + 1 < marks.length ? marks[index + 1].index : jobsText.length;
        map[mark[1]] = jobsText.slice(mark.index, end);
    });
    return map;
}

describe('locale-generate-terms.yml', () => {
    const workflow = jobs(text);

    it('starts only from workflow_dispatch', () => {
        assert.match(text, /^on:\n {2}workflow_dispatch:\n/m);
        assert.equal(/^ {2}push:/m.test(text), false);
        assert.equal(text.includes('locale-terms-wait'), false);
        assert.equal(text.includes('LOCALE_TERMS_WAIT_MINUTES'), false);
        assert.equal(text.includes('needs.wait'), false);
    });

    it('keeps the force input', () => {
        assert.match(text, /^ {6}force:\n {8}description:.*\n {8}type: boolean\n {8}default: false$/m);
        assert.match(text, /if \[ "\$\{\{ inputs\.force \}\}" = "true" \]/);
    });

    it('runs extract alone, serialized, and never cancelled', () => {
        assert.deepEqual(Object.keys(workflow), ['extract']);
        const job = workflow.extract;
        assert.equal(/^ {4}needs:/m.test(job), false);
        assert.equal(/^ {4}if:/m.test(job), false);
        assert.match(job, /^ {6}group: locale-terms-extract$/m);
        assert.match(job, /^ {6}cancel-in-progress: false$/m);
        assert.match(job, /^ {10}ref: master$/m);
        assert.match(job, /^ {6}contents: write$/m);
        assert.match(job, /^ {6}pull-requests: write$/m);
    });
});
