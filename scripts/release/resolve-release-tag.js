#!/usr/bin/env node
'use strict';
/**
 * Prints the real tag of a published release.
 *
 * GitHub can fire `release: published` while the draft still carries its
 * placeholder `untagged-<hash>` tag, and the event payload never changes. This
 * reads the release by id until the tag is real, so the stable-version checks
 * downstream keep their strict rule.
 *
 * Usage: node scripts/release/resolve-release-tag.js
 * Env:   GH_TOKEN, GH_REPO, RELEASE_ID, EVENT_TAG, INPUT_TAG (manual dispatch)
 * Writes `tag=<tag>` to $GITHUB_OUTPUT.
 */
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');

const PLACEHOLDER = /^untagged-/;
const sleep = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

function resolveTag({ eventTag, readTag, attempts = 15, delayMs = 20000, wait = sleep }) {
    let tag = eventTag;
    for (let i = 0; PLACEHOLDER.test(tag) && i < attempts; i++) {
        wait(delayMs);
        tag = readTag();
    }
    return tag;
}

module.exports = { resolveTag };

if (require.main === module) {
    const { INPUT_TAG, EVENT_TAG, RELEASE_ID, GH_REPO } = process.env;
    const tag = INPUT_TAG || resolveTag({
        eventTag: EVENT_TAG,
        readTag: () => execFileSync('gh', ['api', `repos/${GH_REPO}/releases/${RELEASE_ID}`, '--jq', '.tag_name'], { encoding: 'utf8' }).trim(),
    });
    if (PLACEHOLDER.test(tag)) {
        console.error(`::error::Release ${RELEASE_ID} still has the placeholder tag ${tag} after waiting. Dispatch the workflow with the real tag.`);
        process.exit(1);
    }
    fs.appendFileSync(process.env.GITHUB_OUTPUT, `tag=${tag}\n`);
}
