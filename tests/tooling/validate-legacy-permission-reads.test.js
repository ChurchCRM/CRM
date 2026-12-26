const assert = require('node:assert/strict');
const test = require('node:test');

const { findViolations } = require('../../scripts/lint/validate-legacy-permission-reads');

test('flags every way of reading an old permission switch', () => {
    for (const line of [
        '$user->getAdmin()',
        '$user->isFinance()',
        'UserQuery::create()->filterByManageGroups(true)',
        'UserQuery::create()->filterByNotes(true)',
        '$currentUser->getNotes()',
        'AuthenticationManager::getCurrentUser()->getNotes()',
        "'SELECT usr_EditRecords FROM user_usr'",
        "$user->isEnabledSecurity('bAddEvent')",
    ]) {
        assert.deepEqual(findViolations('src/people/x.php', `<?php\n${line};`), ['src/people/x.php:2'], line);
    }
});

test('allows role checks, comments and the authorization service', () => {
    for (const line of ['$user->isAdmin()', '$user->isFinanceEnabled()', '$note->getNotes()', '$assignment->getNotes()', " * such as 'bEmailMailto'"]) {
        assert.deepEqual(findViolations('src/people/x.php', line), [], line);
    }
    assert.deepEqual(findViolations('src/ChurchCRM/Authorization/AuthorizationService.php', '$user->getAdmin()'), []);
});
