const assert = require("node:assert/strict");
const { execFileSync } = require("node:child_process");
const { readFileSync } = require("node:fs");
const path = require("node:path");
const test = require("node:test");

const demo = path.join(__dirname, "../../src/admin/demo");
const script = path.join(__dirname, "generate-demo-import-pack.js");
const files = ["people.csv", "giving-detail.csv", "pledges.csv"];

// Running the generator rewrites the committed pack, which is its normal job.
const generate = () => {
    execFileSync(process.execPath, [script]);
    return files.map((file) => readFileSync(path.join(demo, "import-pack", file), "utf8"));
};

test("generator succeeds and repeated runs are identical", () => {
    assert.deepEqual(generate(), generate());
});

test("deceased people are not added to groups", () => {
    const { families, individuals } = JSON.parse(readFileSync(path.join(demo, "people.json"), "utf8"));
    const deceased = [...families.flatMap((family) => family.members), ...individuals]
        .filter((person) => person.dateDeceased);
    assert.ok(deceased.length > 0);

    const [header, ...rows] = generate()[0].trim().split("\n").map((line) => line.slice(1, -1).split('","'));
    const column = (name) => header.indexOf(name);
    for (const person of deceased) {
        const matches = rows.filter((row) => row[column("First Name")] === person.firstName
            && row[column("Last Name")] === person.lastName
            && row[column("Birth Year")] === String(person.birthYear ?? ""));
        assert.ok(matches.length > 0);
        for (const row of matches) {
            assert.equal(row[column("Group")], "");
        }
    }
});
