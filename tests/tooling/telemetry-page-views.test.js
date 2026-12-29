const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const src = path.join(__dirname, '../../src');
const include = 'PageTelemetry.php';

function read(file) {
    return fs.readFileSync(path.join(src, file), 'utf8');
}

test('every member-facing surface includes the page-view telemetry', () => {
    // Legacy pages capture through the shared header.
    assert.ok(read('Include/Header.php').includes(`'/PageTelemetry.php'`), 'Header.php must include PageTelemetry');
    // Portal pages capture at the render choke point every rendered page passes
    // through exactly once (middleware-only and redirect/JSON paths must not count).
    const portalTwig = read('ChurchCRM/Portal/PortalTwig.php');
    const renderBody = portalTwig.slice(
        portalTwig.indexOf('private static function renderTemplate('),
        portalTwig.indexOf("return $response->withHeader('Content-Type'"),
    );
    assert.ok(renderBody.includes('Include/PageTelemetry.php'), 'PortalTwig::renderTemplate must include PageTelemetry');
    assert.ok(!preparePageBody(portalTwig).includes('PageTelemetry'), 'PortalTwig::preparePage must not capture (it can run twice per request)');
    // The public-facing pages (public calendar, self-service pages, the kiosk
    // device page) capture through the logged-out layout — run inside PHP, not
    // printed as page text.
    assert.ok(headerRunsTelemetryInsidePhp(read('Include/HeaderNotLoggedIn.php')), 'HeaderNotLoggedIn.php must run PageTelemetry inside PHP, not print it as page text');
    // The standalone registration-closed page has no shared header and captures from its own template.
    assert.ok(read('kiosk/templates/registration-closed.php').includes('/Include/PageTelemetry.php'), 'the kiosk registration-closed page must include PageTelemetry');
});

test('each surface entry exposes its Slim app so PageTelemetry resolves route patterns', () => {
    for (const file of ['portal/index.php', 'kiosk/index.php', 'external/index.php']) {
        assert.ok(read(file).includes(`$GLOBALS['app'] = $app`), `${file} must register its app in $GLOBALS['app']`);
    }
});

test('the portal error handler captures under a fixed label, never the request path', () => {
    const portalTwig = read('ChurchCRM/Portal/PortalTwig.php');
    const start = portalTwig.indexOf('public static function createErrorHandler(');
    const end = portalTwig.indexOf('private static function renderThemeFailure(');
    assert.ok(
        portalTwig.slice(start, end).includes("'/portal/error'"),
        'portal error pages must capture under /portal/error, never a server-derived path',
    );
});

function preparePageBody(portalTwig) {
    const start = portalTwig.indexOf('public static function preparePage(');
    const end = portalTwig.indexOf('public static function create(');
    return portalTwig.slice(start, end);
}

function headerRunsTelemetryInsidePhp(header) {
    const include = header.indexOf("require __DIR__ . '/PageTelemetry.php';");
    if (include === -1) {
        return false;
    }
    const open = header.lastIndexOf('<?php', include);
    return open !== -1 && header.lastIndexOf('?>', include) < open;
}
