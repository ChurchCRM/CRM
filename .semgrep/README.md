# ChurchCRM local Semgrep XSS rule

The local echoed-request.yml is a project-specific replacement for the
Semgrep Registry PHP request-to-echo taint rule
https://semgrep.dev/r/php.lang.security.injection.echoed-request.echoed-request
(reviewed 17 October 2026). The upstream rule's three request sources, echo
sink and other sanitizers are preserved, plus these narrowly reviewed cases:

- InputUtils::escapeHTML() and InputUtils::escapeAttribute() escape via
  htmlspecialchars(stripslashes($s), ENT_QUOTES, 'UTF-8').
- A PHP integer cast prevents markup injection in an echo expression.

InputUtils::jsonEncodeForScript() is **not** an HTML output sanitizer and
remains tainted outside its intended script context. Other routines that only
filter input must not be added casually.

The original registry rule is excluded by exact rule ID, avoiding duplicate
findings, while the full p/security-audit, p/owasp-top-ten and p/php packs
remain active. The local rule has a different ID so exclusion does not
suppress it. When the upstream Semgrep rule changes, compare its sources,
sinks and sanitizers before updating this fork.

Run the regression fixture offline (no PHP web server required):

    semgrep --test .semgrep/

The sibling echoed-request.php intentionally contains unsafe examples;
CI excludes that fixture from normal SARIF scanning, but the dedicated test
step must pass. It verifies that escaped values are clean while raw
GET/POST/REQUEST values, a text-only cleaner and JavaScript-context encoding
still report XSS findings. CI blocks on this fixture test and retains its
existing historical behavior of uploading other Semgrep findings.

## Twig templates

`twig-templates.yml` replaces the registry rules
`generic.html-templates.security.var-in-href.var-in-href` and
`generic.html-templates.security.var-in-script-tag.var-in-script-tag`
(both excluded by ID in `security-analysis.yml`). It adds the sanitizers
Twig templates here use: `url()` in an `href`, the server-built `loginUrl`
and `member.adminConsoleUrl`, the email classes' `fullURL` and `churchCRMURL`, the
http(s)-checked report letterhead addresses, and `|json_encode(json_flags)|raw` in a
`<script>`. Do not add `nosemgrep` comments to a template for these cases.

## Dockerfile last-user-is-root exclusion

The registry rule `dockerfile.security.last-user-is-root.last-user-is-root`
is excluded by exact rule ID in `security-analysis.yml`. The production
Apache image ends with `USER www-data`, but the Render PaaS adapter
(`docker/paas/render/Dockerfile`) must start as root: Render attaches the
persistent disk root-owned with no platform hook to initialize it, so the
entrypoint starts as root, chowns the disk to www-data, and Apache then
serves as UID 33 (verified in `docker/paas/VERIFICATION.md`). A `nosemgrep`
comment on the adapter did not suppress the finding, so the exclusion
lives here like the other exact-ID exclusions. Any future Dockerfile that
ends as root for a different reason needs its own review before this
exclusion is relied on for it.
