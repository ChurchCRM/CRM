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
    // Portal pages capture through the portal's own render hook.
    const portalTwig = read('ChurchCRM/Portal/PortalTwig.php');
    assert.ok(preparePageBody(portalTwig).includes(`'/Include/PageTelemetry.php'`), 'PortalTwig::preparePage must include PageTelemetry');
    // The public-facing pages (public calendar, self-service pages) capture through the logged-out layout.
    assert.ok(read('Include/HeaderNotLoggedIn.php').includes(`'/PageTelemetry.php'`), 'HeaderNotLoggedIn.php must include PageTelemetry');
    // Kiosk pages capture from the kiosk's own templates.
    assert.ok(read('kiosk/templates/kioskDevices/event-attendance-view.php').includes('/Include/PageTelemetry.php'), 'the kiosk device page must include PageTelemetry');
    assert.ok(read('kiosk/templates/registration-closed.php').includes('/Include/PageTelemetry.php'), 'the kiosk registration-closed page must include PageTelemetry');
});

test('each surface entry exposes its Slim app so PageTelemetry resolves route patterns', () => {
    for (const file of ['portal/index.php', 'kiosk/index.php', 'external/index.php']) {
        assert.ok(read(file).includes(`$GLOBALS['app'] = $app`), `${file} must register its app in $GLOBALS['app']`);
    }
});

function preparePageBody(portalTwig) {
    const start = portalTwig.indexOf('public static function preparePage(');
    const end = portalTwig.indexOf('}', portalTwig.indexOf('PageTelemetry', start));
    return portalTwig.slice(start, end);
}
