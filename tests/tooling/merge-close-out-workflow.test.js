const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");

const workflow = fs.readFileSync(path.join(__dirname, "../../.github/workflows/merge-close-out.yml"), "utf8");

test("fork merges get a write token without running fork code", () => {
    assert.match(workflow, /^ {2}pull_request_target:\n {4}types: \[closed\]$/m);
    assert.doesNotMatch(workflow, /^\s*ref:|head\.sha|head\.ref/m);
});
