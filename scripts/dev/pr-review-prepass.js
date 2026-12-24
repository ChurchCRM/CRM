#!/usr/bin/env node
// Usage: node scripts/dev/pr-review-prepass.js <PR number|URL>
// The deterministic half of /pr-review: facts and grep signals from `gh`, no model calls.
const { execFileSync } = require("node:child_process");

const number = String(process.argv[2] || "").match(/(\d+)\/?$/)?.[1];
if (!number) {
    console.error("Usage: node scripts/dev/pr-review-prepass.js <PR number|URL>");
    process.exit(2);
}
const gh = (...args) => execFileSync("gh", args, { encoding: "utf8", maxBuffer: 128 * 1024 * 1024 });
const json = (...args) => JSON.parse(gh(...args));

const pr = json("pr", "view", number, "--json", "title,body,author,headRefOid,headRefName,files,closingIssuesReferences,isDraft,createdAt");
const files = pr.files.map((f) => f.path);
const { owner: { login: owner }, name } = json("repo", "view", "--json", "owner,name");

const others = json("pr", "list", "--author", pr.author.login, "--state", "all", "--limit", "20", "--json", "number,createdAt")
    .filter((p) => p.number !== Number(number));
const weeks4 = Date.now() - 28 * 864e5;
const opening = others.length === 0 ? "Welcome to ChurchCRM" : new Date(others[0].createdAt) < weeks4 ? "Welcome back" : "Thanks";

const threads = json(
    "api", "graphql", "-f",
    `query={repository(owner:"${owner}",name:"${name}"){pullRequest(number:${number}){reviewThreads(first:100){nodes{isResolved isOutdated path}}}}}`,
).data.repository.pullRequest.reviewThreads.nodes.filter((t) => !t.isResolved);

const any = (re) => files.filter((f) => re.test(f));
const areas = {
    "RBAC (routes, middleware, auth)": any(/routes\/|Middleware|\/Auth\/|api\/routes|Permission|Role/i),
    "Schema or upgrade": any(/^orm\/schema\.xml$|^src\/mysql\//),
    "Query View (frozen)": any(/QueryView\.php|QueryList\.php/),
    "Closed src/skin/js/": any(/^src\/skin\/js\//),
    "People or family surfaces": any(/Person|Family|People|Famil|Directory|Roster|Label/i),
    "UI (light/dark, tablet/phone pass)": any(/^webpack\/|^src\/skin\/|\.twig$|\/views\//),
    "Locale files (never hand-edit)": any(/^locale\/|^src\/locale\//),
    "Workflows": any(/^\.github\//),
};
const isTest = (f) => /^cypress\/|^tests\//.test(f);
const behavior = files.filter((f) => /^(src|webpack)\/.*\.(php|twig|js|ts)$/.test(f) && !/^src\/(vendor|mysql|locale)\//.test(f));

const signals = [
    [/\bstyle="/, "static style attribute"],
    [/bootbox\.(confirm|alert)/, "native bootbox dialog"],
    [/header\(\s*['"]Location/, "raw Location redirect"],
    [/RunQuery\(|->query\(\s*["'](SELECT|UPDATE|DELETE|INSERT)/i, "raw SQL"],
    [/strtotime\(|createFromFormat\(/, "date parsing outside DateTimeUtils"],
    [/\b(var_dump|print_r|console\.log|dd)\(/, "debug leftover"],
    [/\bdie\(|\bexit\(/, "die/exit"],
];
const hits = [];
let file = "";
for (const line of gh("pr", "diff", number).split("\n")) {
    if (line.startsWith("+++ ")) file = line.slice(6);
    else if (line.startsWith("+") && /\.(php|twig|js|ts)$/.test(file) && !isTest(file)) {
        for (const [re, label] of signals) if (re.test(line)) hits.push(`${label}: ${file}: ${line.slice(1).trim().slice(0, 90)}`);
    }
}

const out = [
    `PR #${number} by @${pr.author.login}${pr.isDraft ? " (draft)" : ""} - ${pr.title} (${pr.title.length} chars)`,
    `head ${pr.headRefOid.slice(0, 9)} on ${pr.headRefName} | ${files.length} files | opening: "${opening}, @${pr.author.login}."`,
    `Linked issue: ${pr.closingIssuesReferences.map((i) => `#${i.number}`).join(", ") || (/Fixes #\d+|Part of #\d+/.test(pr.body) ? "in body only" : "NONE (hard block for feature or fix)")}`,
    `Tests: ${files.some(isTest) ? "changed" : behavior.length ? "NONE changed for behavior files (hard block for feature or fix)" : "n/a, no behavior files"}`,
    `UI pass stated in body: ${/light.{0,40}dark|dark.{0,40}light/is.test(pr.body) ? "yes" : "no"}`,
    `Unresolved threads: ${threads.length}`,
    "Touched areas:",
    ...Object.entries(areas).filter(([, v]) => v.length).map(([k, v]) => `  ${k}: ${v.slice(0, 4).join(", ")}${v.length > 4 ? ` +${v.length - 4}` : ""}`),
    `Added-line signals: ${hits.length ? `\n  ${hits.join("\n  ")}` : "none"}`,
];
console.log(out.join("\n"));
