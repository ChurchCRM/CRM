const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

function jobs(relative) {
    const text = read(relative);
    const jobsIndex = text.indexOf('\njobs:\n');
    assert.notEqual(jobsIndex, -1, `${relative} has no jobs block`);
    const jobsText = text.slice(jobsIndex + '\njobs:\n'.length);
    const marks = [...jobsText.matchAll(/^  ([A-Za-z0-9_-]+):\n/gm)];
    const map = {};
    marks.forEach((mark, index) => {
        const end = index + 1 < marks.length ? marks[index + 1].index : jobsText.length;
        map[mark[1]] = jobsText.slice(mark.index, end);
    });
    return map;
}

function shellLines(text, scriptIndent) {
    const lines = text.split('\n');
    const out = [];
    let inScript = false;
    const body = new RegExp(`^ {${scriptIndent}}`);
    for (const line of lines) {
        if (/^\s+run: \|$/.test(line)) {
            inScript = true;
            continue;
        }
        if (/^\s+run: /.test(line)) {
            out.push(line);
            inScript = false;
            continue;
        }
        if (!inScript) continue;
        if (line.trim() === '' || body.test(line)) out.push(line);
        else inScript = false;
    }
    return out;
}

describe('marketing-capture-assets.yml', () => {
    const workflow = jobs('.github/workflows/marketing-capture-assets.yml');

    it('runs the other locales only after English', () => {
        assert.equal(workflow.capture_en.includes('\n    needs:'), false);
        assert.match(workflow.capture, /^ {4}needs: capture_en$/m);
    });

    it('merges only after English and the other locales', () => {
        assert.match(workflow.merge, /^ {4}needs: \[capture_en, capture\]$/m);
    });

    it('publishes only on a release tag, after the merge', () => {
        assert.match(workflow.publish, /^ {4}needs: merge$/m);
        assert.match(workflow.publish, /^ {4}if: startsWith\(github\.ref, 'refs\/tags\/'\)$/m);
    });
});

describe('draft-to-published release lifecycle', () => {
    const release = read('.github/workflows/release-publish.yml');
    const capture = read('.github/workflows/marketing-capture-assets.yml');

    it('creates a draft without starting a capture', () => {
        assert.match(release, /gh release create[\s\S]*?--draft/);
        assert.doesNotMatch(release, /marketing-capture-assets\.yml|marketing_capture:/);
        assert.match(jobs('.github/workflows/release-publish.yml').start_next, /^ {4}needs: publish$/m);
    });

    it('starts one independent capture on publication and supports manual retries', () => {
        assert.match(capture, /^on:\n  release:\n    types: \[published\]\n  workflow_dispatch:\n\npermissions:/m);
    });

    it('checks out the triggering release commit throughout the capture', () => {
        const workflow = jobs('.github/workflows/marketing-capture-assets.yml');
        for (const job of [workflow.capture_en, workflow.capture, workflow.merge]) {
            assert.match(job, /uses: actions\/checkout@/);
            assert.doesNotMatch(job, /^\s+ref:/m);
        }
        assert.match(capture, /group: marketing-capture-assets-\$\{\{ github\.ref \}\}/);
    });
});

describe('marketing-capture-check.yml', () => {
    const text = read('.github/workflows/marketing-capture-check.yml');
    const workflow = jobs('.github/workflows/marketing-capture-check.yml');

    it('runs daily and on demand', () => {
        assert.match(text, /cron: "17 5 \* \* \*"/);
        assert.match(text, /workflow_dispatch:/);
    });

    it('skips draft pull requests', () => {
        assert.match(text, /types: \[opened, reopened, synchronize, ready_for_review\]/);
        assert.match(workflow.capture_en, /github\.event\.pull_request\.draft != true/);
    });

    it('captures English only and never publishes', () => {
        assert.deepEqual(Object.keys(workflow), ['capture_en']);
        assert.match(workflow.capture_en, /locale: en/);
        assert.equal(text.includes('Publish visuals'), false);
        assert.equal(text.includes('workflow run'), false);
        assert.equal(text.includes('matrix:'), false);
    });
});

describe('marketing-capture action', () => {
    const action = read('.github/actions/marketing-capture/action.yml');

    it('passes the locale to the shell through the environment', () => {
        assert.match(action, /LOCALE: \$\{\{ inputs\.locale \}\}/);
        assert.match(action, /capture-all-locales\.js "\$LOCALE"/);
        for (const line of shellLines(action, 8)) {
            assert.equal(line.includes('${{'), false, line);
        }
    });
});
