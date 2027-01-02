const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');
const ts = require('typescript');

const source = fs.readFileSync(path.join(__dirname, '../../webpack/utils/phone-format.ts'), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
const context = { exports: {} };
vm.runInNewContext(compiled, context);
const { formatPhone, trimDanglingSeparators, caretAfterDigits } = context.exports;

const US = '(999) 999-9999';

test('US number formats progressively without placeholders', () => {
    assert.equal(formatPhone('5', US), '(5');
    assert.equal(formatPhone('555123', US), '(555) 123');
    assert.equal(formatPhone('5551234567', US), '(555) 123-4567');
});

test('backspacing over a separator leaves no dangling literal', () => {
    assert.equal(formatPhone('(555) ', US), '(555');
    assert.equal(formatPhone('', US), '');
});

test('local numbers longer than the mask keep every digit', () => {
    assert.equal(formatPhone('015112345678', '9999 9999999'), '0151 1234567 8');
    assert.equal(formatPhone('5512345678', '99 9999 9999'), '55 1234 5678');
    assert.equal(formatPhone('99999999', '999 99 999'), '999 99 999');
    assert.equal(formatPhone('89123456789', '+9 (999) 999 99 99'), '+8 (912) 345 67 89');
    assert.equal(formatPhone('891234567890', '+9 (999) 999 99 99'), '+8 (912) 345 67 89 0');
});

test('Norwegian mobile and landline masks fill as typed', () => {
    assert.equal(formatPhone('91234567', '999 99 999'), '912 34 567');
    assert.equal(formatPhone('22123456', '99 99 99 99'), '22 12 34 56');
});

test('international numbers with 1 to 3 digit dialing codes keep all digits', () => {
    assert.equal(formatPhone('+1 555 123 4567', US), '+15551234567');
    assert.equal(formatPhone('+47 912 34 567', US), '+4791234567');
    assert.equal(formatPhone('+353 87 123 4567', US), '+353871234567');
    assert.equal(formatPhone('+', US), '+');
});

test('a typed plus is kept when the mask itself starts with one', () => {
    assert.equal(formatPhone('+', '+9 (999) 999 99 99'), '+');
    assert.equal(formatPhone('+7 912 345 67 89', '+9 (999) 999 99 99'), '+7 (912) 345 67 89');
});

test('extension mask continues after the main number', () => {
    assert.equal(formatPhone('555123456712', '(999) 999-9999 x99999'), '(555) 123-4567 x12');
});

test('dangling separators are trimmed before saving', () => {
    assert.equal(trimDanglingSeparators('(555) 123-'), '(555) 123');
    assert.equal(trimDanglingSeparators('(555) 123-4567 x'), '(555) 123-4567');
    assert.equal(trimDanglingSeparators('+'), '');
});

test('caret lands after the requested digit', () => {
    assert.equal(caretAfterDigits('(555) 123', 4), 7);
    assert.equal(caretAfterDigits('(555) 123', 0), 0);
});
