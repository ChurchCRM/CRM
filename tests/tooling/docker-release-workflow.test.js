const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release.yml'), 'utf8');
const gate = workflow.split('\n  gate:')[1]?.split('\n  build-and-push:')[0] || '';
const publish = workflow.split('\n  build-and-push:')[1] || '';

test('no image is pushed until the release candidate passes the gate', () => {
    assert.match(publish, /^    needs: gate$/m);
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
    assert.match(readme, /^    needs: build-and-push$/m);
    assert.match(readme, /readme-filepath: docker\/DOCKERHUB-README\.md/);
    assert.match(readme, /if: steps\.latest\.outputs\.publish == 'true'/);
});
