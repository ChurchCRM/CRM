const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release.yml'), 'utf8');
const syncWorkflow = fs.readFileSync(
    path.join(__dirname, '../../.github/workflows/dockerhub-description-sync.yml'),
    'utf8',
);
const gate = workflow.split('\n  gate:')[1]?.split('\n  build-and-push:')[0] || '';
const publish = workflow.split('\n  build-and-push:')[1] || '';

function publishReadmeCheckout(readme) {
    const step = readme.split(/\n      - /).find((candidate) => /^\s*uses: actions\/checkout@/m.test(candidate)) || '';
    const lines = step.split('\n');
    const start = lines.findIndex((line) => /^\s*sparse-checkout:/.test(line));
    if (start === -1) return { entries: [], coneMode: true };
    const keyIndent = lines[start].match(/^ */)[0].length;
    const inline = lines[start].replace(/^\s*sparse-checkout:\s*/, '').trim();
    const entries = [];
    if (/^[|>][+-]?$/.test(inline)) {
        for (let index = start + 1; index < lines.length; index += 1) {
            if (!lines[index].trim()) continue;
            if (lines[index].match(/^ */)[0].length <= keyIndent) break;
            entries.push(lines[index].trim());
        }
    } else {
        entries.push(...inline.split(',').map((entry) => entry.trim()).filter(Boolean));
    }
    return {
        entries,
        coneMode: !/^\s*sparse-checkout-cone-mode:\s*false\b/m.test(step),
    };
}

test('no image is pushed until the release candidate passes the gate', () => {
    assert.match(publish, /^    needs: \[resolve, gate\]$/m);
    assert.doesNotMatch(gate, /push: true/);
    assert.match(gate, /load: true/);
    assert.match(publish, /push: true/);
});

test('the gate runs what a church does with the image, on the candidate', () => {
    const order = [
        'tags: churchcrm-candidate:apache',
        'node tests/docker/test-production-image.js churchcrm-candidate:apache apache',
        'node tests/docker/test-production-compose.js churchcrm-candidate:apache 18080 --serves-app',
        'node tests/docker/test-lifecycle.js churchcrm-candidate:apache',
        'node tests/docker/test-upgrade.js "$REGISTRY/$IMAGE_NAME:$PREVIOUS-php8-apache" churchcrm-candidate:apache',
        'image: local://churchcrm-candidate:apache',
    ].map((step) => gate.indexOf(step));
    assert.ok(order.every((index) => index >= 0), `missing gate step: ${order}`);
    assert.deepEqual(order, [...order].sort((a, b) => a - b));
    assert.match(gate, /only-severities: critical,high\n\s+only-fixed: true\n\s+exit-code: true/);
});

test('the gate verifies the release archive before it builds from it', () => {
    assert.ok(gate.indexOf('sha256sum --check') < gate.indexOf('prepare-release-context.js'));
});

test('the Docker Hub readme checkout uses a directory accepted by cone mode', () => {
    const readmeCheckout = workflow
        .split('      - name: Checkout the readme')[1]
        ?.split('      # An older release republished by hand')[0] || '';

    assert.match(readmeCheckout, /^\s+ sparse-checkout: docker$/m);
    assert.doesNotMatch(readmeCheckout, /sparse-checkout:\s*docker\/DOCKERHUB-README\.md/);
});

test('the Docker Hub readme is published after the images, for the latest release only', () => {
    const readme = workflow.split('\n  publish-readme:')[1] || '';
    assert.match(readme, /^    needs: \[resolve, build-and-push\]$/m);
    assert.match(readme, /readme-filepath: docker\/DOCKERHUB-README\.md/);
    assert.match(readme, /if: steps\.latest\.outputs\.publish == 'true'/);
});

test('the publish-readme checkout is a cone-mode directory that includes the readme', () => {
    const readme = workflow.split('\n  publish-readme:')[1] || '';
    const { entries, coneMode } = publishReadmeCheckout(readme);
    const readmeFile = readme.match(/readme-filepath:\s*(\S+)/)?.[1];
    assert.equal(readmeFile, 'docker/DOCKERHUB-README.md');
    assert.ok(entries.length > 0, 'publish-readme has a sparse-checkout path');
    if (coneMode) {
        const fileEntries = entries.filter((entry) => /\.[^/]+$/.test(entry));
        assert.deepEqual(fileEntries, [], `cone mode rejects file paths in sparse-checkout: ${fileEntries.join(', ')}`);
    }
    const covered = coneMode
        ? entries.some((entry) => readmeFile.startsWith(`${entry.replace(/\/$/, '')}/`))
        : entries.includes(readmeFile);
    assert.ok(covered, `${readmeFile} is covered by sparse-checkout ${JSON.stringify(entries)}`);
});

test('the Docker Hub description sync is dispatch-only and builds no image', () => {
    assert.match(syncWorkflow, /^on:\n {2}workflow_dispatch:\n/m);
    assert.doesNotMatch(syncWorkflow, /^ {2}(pull_request|push|schedule|release):/m);
    assert.doesNotMatch(syncWorkflow, /build-push-action|setup-buildx|login-action|docker build|push: true/);
});

test('the Docker Hub description sync reuses the release publish step', () => {
    assert.match(syncWorkflow, /^ {2}contents: read$/m);
    assert.doesNotMatch(syncWorkflow, /contents: write/);
    assert.match(syncWorkflow, /sparse-checkout: docker\n\s+persist-credentials: false/);
    assert.match(
        syncWorkflow,
        /uses: peter-evans\/dockerhub-description@1b9a80c056b620d92cedb9d9b5a223409c68ddfa # v5\.0\.0/,
    );
    assert.match(syncWorkflow, /username: \$\{\{ secrets\.DOCKERHUB_USERNAME \}\}/);
    assert.match(syncWorkflow, /password: \$\{\{ secrets\.DOCKERHUB_TOKEN \}\}/);
    assert.match(syncWorkflow, /repository: churchcrm\/crm/);
    assert.match(syncWorkflow, /readme-filepath: docker\/DOCKERHUB-README\.md/);
    assert.match(syncWorkflow, /short-description: Free, open-source church management software/);
});
