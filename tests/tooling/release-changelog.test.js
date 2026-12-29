const test = require('node:test');
const assert = require('node:assert/strict');
const { formatReleaseNotes } = require('../../scripts/release/release-changelog');

const publishedAt = '2026-12-23T12:00:00';

test('normalize mixed line endings in notes with their own heading', () => {
    const body = '# Release notes\r\n\r\n**Release Date**: December 2026\n\n- First\r\n- Second\r\n';
    assert.equal(formatReleaseNotes('Release', body, publishedAt), '# Release notes\n\n**Release Date**: December 2026\n\n- First\n- Second\n');
});

test('normalize line endings when adding a release heading', () => {
    const body = '- First\r\n- Second\r- Third\n';
    assert.equal(formatReleaseNotes('Release', body, publishedAt), '# Release\n\n**Release Date**: December 23, 2026\n\n---\n\n- First\n- Second\n- Third\n');
});
