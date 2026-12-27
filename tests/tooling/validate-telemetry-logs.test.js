const { test } = require('node:test');
const assert = require('node:assert/strict');
const { findViolations } = require('../../scripts/lint/validate-telemetry-logs');

const lines = (php) => findViolations(php).map(({ line }) => line);

test('a log message that carries a value fails', () => {
    for (const message of ["'Saved ' . $name", '"Saved $name"', '$e->getMessage()', "sprintf('Saved %s', $name)", "gettext('Saved')"]) {
        assert.deepEqual(lines(`<?php\n$logger->warning(${message}, ['x' => 1]);`), [2], message);
    }
    assert.deepEqual(lines("<?php $logger?->error(\n  'Saved ' . $name\n);"), [1]);
    assert.deepEqual(lines('<?php $this->log("Sent to $phone", \'error\');'), [1]);
});

test('fixed text passes, with any value in the context', () => {
    for (const message of ["'Could not save it, sorry (again)'", '"It\'s fixed"', "'One ' . 'two'"]) {
        assert.deepEqual(lines(`<?php $logger->error(${message}, ['name' => $name]);`), [], message);
    }
});

test('loggers that stay on the server are not checked', () => {
    assert.deepEqual(lines("<?php LoggerUtils::getAuthLogger()->warning('Signed in ' . $name); $logger->info($name);"), []);
});
