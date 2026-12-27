const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { execFileSync } = require('node:child_process');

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

// Reproduce the old rolling branch with a CRLF blob committed under LF attributes.
it('can replace a historical rolling branch after line-ending normalization', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'locale-terms-checkout-'));
    let cwd = root;
    const git = (...args) => execFileSync('git', args, { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    try {
        git('init', '-b', 'master');
        git('config', 'core.autocrlf', 'false');
        git('config', 'user.name', 'Test');
        git('config', 'user.email', 'test@example.org');
        fs.mkdirSync(path.join(cwd, 'cypress/data'), { recursive: true });
        fs.writeFileSync(path.join(cwd, 'cypress/data/seed.sql'), 'seed\n');
        fs.writeFileSync(path.join(cwd, '.gitattributes'), '*.md text eol=lf\n');
        git('add', '.gitattributes', 'cypress/data/seed.sql');
        fs.writeFileSync(path.join(cwd, 'changelog.md'), 'old\r\n');
        const blob = git('hash-object', '-w', '--no-filters', 'changelog.md').trim();
        git('update-index', '--add', '--cacheinfo', `100644,${blob},changelog.md`);
        git('commit', '-m', 'Historical changelog');
        git('branch', 'locale/terms/7.9.3');
        git('add', '--renormalize', '.');
        git('commit', '-m', 'Normalize changelog');
        const checkout = path.join(root, 'checkout');
        git('clone', '--no-hardlinks', '--config', 'core.autocrlf=false', root, checkout);
        cwd = checkout;
        fs.writeFileSync(path.join(cwd, 'cypress/data/seed.sql'), '');

        const prepare = text.match(/- name: Prepare Git for the rolling terms branch\n[\s\S]*?run: \|\n((?: {10}[^\n]*\n)+)/)[1];
        execFileSync('bash', ['-e', '-c', prepare], { cwd });
        git('checkout', 'locale/terms/7.9.3');
        assert.equal(git('status', '--porcelain'), '');
        git('checkout', '-B', 'locale/terms/7.9.3', 'master');
        assert.equal(git('status', '--porcelain'), '');
        assert.equal(fs.readFileSync(path.join(cwd, 'changelog.md'), 'utf8'), 'old\n');
    } finally {
        fs.rmSync(root, { recursive: true, force: true });
    }
});
