const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const test = require("node:test");

// The image refuses directory listings on its own, not only through src/.htaccess (#13488).
// A request to the running image can't show this: src/.htaccess also sets Options -Indexes.
const conf = readFileSync(resolve(__dirname, "../../docker/apache/default.conf"), "utf8").replaceAll("\r\n", "\n");
const optionLines = [...conf.matchAll(/^\s*Options\s+(.+)$/gm)].map((match) => match[1].trim());

test("Docker Apache config turns off directory listings for the web root", () => {
  const webRoot = conf.match(/<Directory \/var\/www\/>([\s\S]*?)<\/Directory>/);
  assert.ok(webRoot, "docker/apache/default.conf must configure <Directory /var/www/>");
  const options = webRoot[1].match(/^\s*Options\s+(.+)$/m);
  assert.ok(options, "the web root block must set Options");
  assert.ok(options[1].trim().split(/\s+/).includes("-Indexes"), "web root Options: " + options[1].trim());
});

test("Docker Apache config enables directory listings nowhere", () => {
  for (const line of optionLines) {
    const enabled = line.split(/\s+/).some((flag) => /^\+?Indexes$/i.test(flag) || /^All$/i.test(flag));
    assert.equal(enabled, false, "Options " + line);
  }
});
