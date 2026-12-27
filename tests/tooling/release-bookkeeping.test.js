const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '../..');
const workflow = fs.readFileSync(path.join(root, '.github/workflows/release-bookkeeping.yml'), 'utf8');

describe('release-bookkeeping.yml milestone management', () => {
    it('dates and closes milestones on stable release publication and supports manual retries', () => {
        assert.match(workflow, /^ {4}if: \(github\.event_name == 'release' && !github\.event\.release\.prerelease\) \|\| github\.event_name == 'workflow_dispatch'$/m);
        const job = workflow.slice(workflow.indexOf('  manage-milestones:'));
        assert.match(job, /gh release view "\$CURRENT_TAG" --json publishedAt/);
        assert.match(job, /if \[ "\$open_items" = "0" \]/);
        assert.match(job, /-f state=closed/);
    });
});

describe('release-bookkeeping.yml changelog sync', () => {
    it('has no bookkeeping sync job — the changelog sync is agent-run, not a workflow job', () => {
        assert.doesNotMatch(workflow, /^ {2}sync:$/m);
        assert.doesNotMatch(workflow, /needs: sync/);
        assert.doesNotMatch(workflow, /release-changelog\.js/);
    });
});

describe('release event placeholder tag', () => {
    const { resolveTag } = require('../../scripts/release/resolve-release-tag.js');
    const noWait = () => {};

    it('waits until the release reports its real tag', () => {
        const reads = ['untagged-abc', '7.8.0'];
        const tag = resolveTag({ eventTag: 'untagged-abc', readTag: () => reads.shift(), wait: noWait });
        assert.equal(tag, '7.8.0');
    });

    it('returns a real event tag without reading the release', () => {
        const tag = resolveTag({ eventTag: '7.8.0', readTag: () => assert.fail('read'), wait: noWait });
        assert.equal(tag, '7.8.0');
    });

    it('gives up after the bounded number of attempts', () => {
        let reads = 0;
        const tag = resolveTag({ eventTag: 'untagged-abc', readTag: () => (++reads, 'untagged-abc'), attempts: 3, wait: noWait });
        assert.equal(tag, 'untagged-abc');
        assert.equal(reads, 3);
    });

    for (const file of ['docker-release.yml', 'release-bookkeeping.yml']) {
        it(`${file} reads the tag from the resolve job only`, () => {
            const text = fs.readFileSync(path.join(root, '.github/workflows', file), 'utf8');
            assert.match(text, /^ {2}resolve:\n/m);
            assert.match(text, /run: node scripts\/release\/resolve-release-tag\.js/);
            assert.doesNotMatch(text.slice(text.indexOf('\njobs:')).replace(/(EVENT|INPUT)_TAG: .*/g, ''), /github\.event\.release\.tag_name|inputs\.release_tag|github\.event\.inputs\.tag/);
        });
    }
});
