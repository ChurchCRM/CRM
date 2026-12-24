#!/usr/bin/env node
// Usage: node scripts/dev/pr-merge-status.js <PR number|URL> [--resolve=ID,ID] [--approve]
// Reports every gate that keeps a PR from CodeRabbit approval. Makes no model calls.
const { execFileSync } = require("node:child_process");

const [target, ...flags] = process.argv.slice(2);
const number = String(target || "").match(/(\d+)\/?$/)?.[1];
if (!number) {
    console.error("Usage: node scripts/dev/pr-merge-status.js <PR number|URL> [--resolve=ID,ID] [--approve]");
    process.exit(2);
}
const flag = (name) => flags.find((f) => f === `--${name}` || f.startsWith(`--${name}=`));

const gh = (...args) => execFileSync("gh", args, { encoding: "utf8", maxBuffer: 64 * 1024 * 1024 });
const json = (...args) => JSON.parse(gh(...args));
const bot = (login) => /^coderabbitai/.test(login || "");

const pr = json(
    "pr", "view", number, "--json",
    "headRefOid,reviewDecision,mergeStateStatus,state,title,statusCheckRollup,reviews,comments",
);
if (pr.state !== "OPEN") {
    console.log(`PR #${number} is ${pr.state}: no gates to clear.`);
    process.exit(0);
}
const { owner: { login: owner }, name } = json("repo", "view", "--json", "owner,name");

const threads = json(
    "api", "graphql", "-f",
    `query={repository(owner:"${owner}",name:"${name}"){pullRequest(number:${number}){reviewThreads(first:100){nodes{id isResolved isOutdated path line comments(first:1){nodes{body}}}}}}}`,
).data.repository.pullRequest.reviewThreads.nodes.filter((t) => !t.isResolved);

const resolveIds = (flag("resolve") || "").split("=")[1]?.split(",").filter(Boolean) || [];
const resolved = [];
for (const id of resolveIds) {
    if (threads.some((t) => t.id === id)) {
        gh("api", "graphql", "-f", `query=mutation{resolveReviewThread(input:{threadId:"${id}"}){thread{isResolved}}}`);
        resolved.push(id);
    }
}
const open = threads.filter((t) => !resolved.includes(t.id));

const lastReview = [...pr.reviews].reverse().find((r) => bot(r.author.login) && r.state !== "COMMENTED");
const summary = [...pr.comments].reverse().find((c) => bot(c.author.login) && c.body.includes("pre-merge"))?.body
    || pr.comments.find((c) => bot(c.author.login))?.body || "";
const preMerge = [...summary.matchAll(/pre-merge-checks-(error|warning|inconclusive)\.svg\)&nbsp;([^|]+)\|\s*([^|]*)/g)]
    .map(([, level, check, why]) => `${level}: ${check.trim()} - ${why.replace(/<br>.*/, "").slice(0, 160)}`);
const failingCi = pr.statusCheckRollup
    .filter((c) => !bot(c.name || c.context) && ["FAILURE", "ERROR", "TIMED_OUT", "fail"].includes(c.conclusion || c.state))
    .map((c) => c.name || c.context);

const title = (t) => (t.comments.nodes[0].body.replace(/<picture>[\s\S]*?<\/picture>/g, "").match(/\n\n\*\*([^*]+)\*\*/)?.[1] || "").slice(0, 100);
const lines = [
    `PR #${number} ${pr.state} - ${pr.title} (${pr.title.length} chars)`,
    `head ${pr.headRefOid.slice(0, 9)} | decision ${pr.reviewDecision || "none"} | merge state ${pr.mergeStateStatus}`,
    `CodeRabbit latest review: ${lastReview ? `${lastReview.state} on ${lastReview.commit.oid.slice(0, 9)}` : "none"}`,
    `CI failing: ${failingCi.join(", ") || "none"}`,
    `Pre-merge checks failing: ${preMerge.length ? `\n  ${preMerge.join("\n  ")}` : "none"}`,
    `Open threads: ${open.length ? "" : "none"}`,
    ...open.map((t) => `  ${t.id} ${t.isOutdated ? "[outdated] " : ""}${t.path}:${t.line ?? "-"} ${title(t)}`),
];
if (resolved.length) lines.push(`Resolved now: ${resolved.join(", ")}`);
if (pr.title.length > 72) lines.push("Title over 72 characters: shorten it, no conventional-commit prefix.");

const blocking = open.length > 0 || preMerge.length > 0 || failingCi.length > 0 || pr.title.length > 72;
if (flag("approve")) {
    if (blocking) lines.push("Not posting @coderabbitai approve: a gate above is still blocking.");
    else {
        gh("pr", "comment", number, "--body", "@coderabbitai approve");
        lines.push("Posted @coderabbitai approve.");
    }
}
lines.push(blocking ? "RESULT: blocked" : "RESULT: clear (only the bot's review state may remain)");
console.log(lines.join("\n"));
process.exit(blocking ? 1 : 0);
