const test = require('node:test');
const assert = require('node:assert/strict');
const { findViolations } = require('../../scripts/lint/validate-select-alias-order.js');

const query = (select) =>
    `$q = PledgeQuery::create()->addAsColumn('Total', 'SUM(a)')->withColumn('MAX(b)', 'Name')->select([${select}])->find();`;

test('accepts real columns, then computed columns in the order they are added', () => {
    assert.deepEqual(findViolations('a.php', query("'FundId', 'Total', 'Name'")), []);
});

test('rejects computed columns out of order', () => {
    assert.match(findViolations('a.php', query("'Name', 'Total'"))[0], /a\.php:1 .*\[Total, Name\]/);
});

test('rejects a computed column left out of the list', () => {
    assert.match(findViolations('a.php', query("'Total'"))[0], /\[Total, Name\]/);
});

test('ignores a select() without computed columns', () => {
    assert.deepEqual(findViolations('a.php', "PersonQuery::create()->select(['Id', 'Email'])->find();"), []);
});
