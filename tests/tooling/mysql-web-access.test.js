const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const test = require("node:test");

const readConfig = (file) => readFileSync(resolve(__dirname, "../..", file), "utf8");

test("MySQL .htaccess denies all access and stays out of rewrite generation", () => {
  const config = readConfig("src/mysql/.htaccess");
  assert.match(config, /<IfModule mod_authz_core\.c>\s+Require all denied\s+<\/IfModule>/);
  assert.doesNotMatch(config, /RewriteEngine\s+On/i);
});

test("Docker Apache independently denies MySQL access at the root and under an install prefix", () => {
  const config = readConfig("docker/apache/default.conf");
  const rule = config.match(/<DirectoryMatch "([^"]*mysql[^"]*)">\s+Require all denied\s+<\/DirectoryMatch>/);
  assert.ok(rule, "Expected a filesystem denial for mysql in Docker Apache");

  const directory = new RegExp(rule[1]);
  for (const root of ["/var/www/html", "/var/www/html/churchcrm"]) {
    assert.match(`${root}/mysql`, directory);
    assert.match(`${root}/mysql/upgrade`, directory);
    assert.doesNotMatch(`${root}/mysql-other`, directory);
  }
});

test("nginx examples return 404 for MySQL at the root and under an install prefix", () => {
  const config = readConfig("docker/examples/nginx/default.conf");
  assert.match(config, /^\s*location ~ \^\/mysql\(\/\|\$\)\s*\{\s*deny all;\s*return 404;\s*\}/m);
  assert.match(config, /^#\s+location ~ \^\/churchcrm\/mysql\(\/\|\$\) \{ deny all; return 404; \}/m);
});

test("FrankenPHP examples return 404 for MySQL at the root and under an install prefix", () => {
  const config = readConfig("docker/examples/frankenphp/Caddyfile");
  assert.match(config, /^\s*@mysql path \/mysql \/mysql\/\*\s+respond @mysql 404\s*$/m);
  assert.match(config, /^#\s+@mysql path \/churchcrm\/mysql \/churchcrm\/mysql\/\*\s*\r?\n#\s+respond @mysql 404\s*$/m);
});
