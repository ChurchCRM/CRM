const test = require('node:test');
const assert = require('node:assert/strict');
const { appendReleaseSummary } = require('../../scripts/release/publish-release-summary');

const release = {
    publishedAt: '2026-12-13T23:30:00Z',
    isDraft: false,
    isPrerelease: false,
    body: [
        '# Release notes',
        '',
        '## Upgrade Summary',
        '',
        '**Security fixes:** yes',
        '',
        '- Staff can safely regain access after forgetting a password.',
        '- Finance staff can preview giving statements.',
        '',
        '## Other Changes',
        '- Update development dependencies.',
    ].join('\r\n'),
};

test('append the approved headlines and publish date once, preserving prior entries', () => {
    const existing = { version: '7.8.8', date: '2026-11-25', security: false, headlines: ['A notification center', 'Clearer setup'] };
    const feed = { releases: [existing] };
    assert.equal(appendReleaseSummary(feed, '7.9.0', release), true);
    assert.equal(appendReleaseSummary(feed, '7.9.0', { ...release, body: '' }), false);
    assert.deepEqual(feed.releases, [existing, {
        version: '7.9.0',
        date: '2026-12-13',
        security: true,
        headlines: ['Staff can safely regain access after forgetting a password.', 'Finance staff can preview giving statements.'],
    }]);
});

test('append the explicit no value for a release without security fixes', () => {
    const feed = { releases: [] };
    const notes = release.body.replace('fixes:** yes', 'fixes:** no');
    assert.equal(appendReleaseSummary(feed, '7.9.0', { ...release, body: notes }), true);
    assert.equal(feed.releases[0].security, false);
});

test('leave the feed alone for unpublished releases or incomplete notes', () => {
    const feed = { releases: [] };
    assert.equal(appendReleaseSummary(feed, '7.9.0', { ...release, isDraft: true }), false);
    assert.equal(appendReleaseSummary(feed, '7.9.0-rc1', { ...release, isPrerelease: true }), false);
    assert.throws(() => appendReleaseSummary(feed, '7.9.0', { ...release, body: '## Upgrade Summary\n\n- Just one headline' }), /Upgrade Summary/);
    assert.deepEqual(feed.releases, []);
});
