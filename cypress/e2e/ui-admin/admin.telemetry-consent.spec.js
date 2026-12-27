/// <reference types="cypress" />

async function captureEvents(request) {
    let body = request.body;
    if (request.query.compression === "gzip-js") {
        const bytes = body instanceof ArrayBuffer ? body : new Uint8Array(body.data || body);
        body = await new Response(new Blob([bytes]).stream().pipeThrough(new DecompressionStream("gzip"))).text();
    }
    if (typeof body === "string") {
        if (body.startsWith("data=")) body = atob(new URLSearchParams(body).get("data"));
        body = JSON.parse(body);
    }
    return Array.isArray(body) ? body : body.batch || [body];
}

// Lifecycle events need a readable database that is already at the installed version.
const CURRENT_DATABASE = String.raw`$sqlite = new \Propel\Runtime\Connection\PdoConnection('sqlite::memory:');
$sqlite->exec('CREATE TABLE config_cfg (cfg_id INTEGER, cfg_name TEXT, cfg_value TEXT)');
$sqlite->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$sqlite->exec("INSERT INTO version_ver VALUES (1, '" . \ChurchCRM\Utils\VersionUtils::getInstalledVersion() . "')");
$container = \Propel\Runtime\Propel::getServiceContainer();
$container->setDefaultDatasource('default');
$container->setAdapterClass('default', 'sqlite');
$container->setConnection('default', new \Propel\Runtime\Connection\ConnectionWrapper($sqlite));
require 'src/ChurchCRM/Config/PropelDatabaseMap.php';`;

// PHP captures run after the response, outside Cypress's browser network interceptor.
function serverCaptures(level) {
    const script = String.raw`
namespace ChurchCRM\Service;
require 'src/vendor/autoload.php';
function curl_init($url) { return new \stdClass(); }
function curl_setopt_array($handle, $options) { $GLOBALS['captures'][] = json_decode($options[CURLOPT_POSTFIELDS], true); return true; }
function curl_exec($handle) { return 'Ok'; }
function curl_getinfo($handle, $option) { return 200; }
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
ini_set('memory_limit', '${level === "default" ? "128M" : "-1"}');
\ChurchCRM\dto\SystemURLs::init('', [], realpath('src'));
\ChurchCRM\dto\SystemConfig::init();
$configs = new \ReflectionProperty(\ChurchCRM\dto\SystemConfig::class, 'configs');
$values = $configs->getValue();
$value = static fn ($v) => new class($v) { public function __construct(private string $v) {} public function getValue() { return $this->v; } public function setValue($v) { $this->v = $v; } public function getType() { return 'internal'; } };
$values['sTelemetryLevel'] = $value('${level}');
$values['sSystemID'] = $value('cypress-telemetry');
$values['sTelemetryLifecycleVersion'] = $value(\ChurchCRM\Utils\VersionUtils::getInstalledVersion());
$values['sTelemetryHeartbeatDate'] = $value('2000-01-01');
$configs->setValue(null, $values);
$idPath = sys_get_temp_dir() . '/cypress-telemetry-' . bin2hex(random_bytes(8)) . '.php';
(new \ReflectionProperty(\ChurchCRM\Utils\SystemIdentity::class, 'path'))->setValue(null, $idPath);
${CURRENT_DATABASE}
$dedupeDirectory = $idPath . '-dedupe';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, $dedupeDirectory);
$GLOBALS['captures'] = [];
TelemetryService::capturePageView('/admin/system/debug');
$handler = new \ChurchCRM\Logging\PostHogLogHandler();
try { \ChurchCRM\Utils\MiscUtils::birthDate('2010', '13', '45'); } catch (\Exception $exception) {}
foreach (['/people/person/123?personId=456', '/api/person/%31%32%33/photo/456?token=private', '/api/person/private@example.org/token/private-token'] as $url) {
    $handler->handle(new \Monolog\LogRecord(new \DateTimeImmutable(), 'app', \Monolog\Level::Error, 'Cypress telemetry ' . bin2hex(random_bytes(8)),
        context: ['exception' => $exception, 'route_pattern' => $url, 'role_name' => 'Admin', 'role_flags' => ['isAdmin' => false]], extra: ['url' => $url]));
}
if ('${level}' === 'default') {
    $user = (new \ChurchCRM\model\ChurchCRM\User())->setPersonId(92837465)->setUserName('telemetry-private-user')->setAdmin(false)->setEditRecords(true);
    $provider = new \ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication();
    $provider->__unserialize(['currentUserId' => $user->getId()]);
    (new \ReflectionProperty($provider, 'currentUser'))->setValue($provider, $user);
    \ChurchCRM\Authentication\AuthenticationManager::restoreSessionProvider($provider);
    $logger = new \Monolog\Logger('app', [$handler]);
    (new \ReflectionProperty(\ChurchCRM\Utils\LoggerUtils::class, 'appLogger'))->setValue(null, $logger);
    $app = \Slim\Factory\AppFactory::create();
    $app->addRoutingMiddleware();
    $app->post('/api/groups/{id}', static fn () => new \Laminas\Diactoros\Response())
        ->add(new \ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware());
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/groups/92837465');
    if ($app->handle($request)->getStatusCode() !== 403) {
        throw new \RuntimeException('Expected the Admin middleware to deny the request');
    }
}
$capture = new \ReflectionMethod(TelemetryService::class, 'capture');
$send = static fn ($event, $properties) => $capture->invoke(null, $event, $properties);
TelemetryService::syncLifecycle($send);
TelemetryService::syncLifecycle($send);
@unlink($idPath);
foreach (glob($dedupeDirectory . '/*') as $marker) {
    unlink($marker);
}
rmdir($dedupeDirectory);
echo json_encode($GLOBALS['captures']);`;
    const command = `php -r 'eval(base64_decode("${btoa(script)}"));'`;
    // CI's host PHP differs from the application runtime in the selected Compose service.
    return cy.shell(`if [ "$GITHUB_ACTIONS" = "true" ]; then
        docker compose -f docker/docker-compose.yaml -f docker/docker-compose.parallel.yaml exec -T -w /home/ChurchCRM "webserver-$DEPLOYMENT" ${command}
    else
        ${command}
    fi`).then(({ stdout }) => JSON.parse(stdout));
}

// Runs the real lifecycle path with a fixture registry and returns the captured lifecycle event.
function lifecycleCapture(registryJson) {
    const script = String.raw`
namespace ChurchCRM\Service;
require 'src/vendor/autoload.php';
function curl_init($url) { return new \stdClass(); }
function curl_setopt_array($handle, $options) { $GLOBALS['captures'][] = json_decode($options[CURLOPT_POSTFIELDS], true); return true; }
function curl_exec($handle) { return 'Ok'; }
function curl_getinfo($handle, $option) { return 200; }
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
\ChurchCRM\dto\SystemURLs::init('', [], realpath('src'));
\ChurchCRM\dto\SystemConfig::init();
$fixtures = sys_get_temp_dir() . '/cypress-registry-' . bin2hex(random_bytes(8));
mkdir($fixtures);
file_put_contents($fixtures . '/registry.json', base64_decode('${btoa(registryJson)}'));
putenv('CHURCHCRM_PLUGIN_FIXTURES=' . $fixtures);
$_SESSION = [];
${CURRENT_DATABASE}
$configs = new \ReflectionProperty(\ChurchCRM\dto\SystemConfig::class, 'configs');
$values = $configs->getValue();
$value = static fn ($v) => new class($v) { public function __construct(private string $v) {} public function getValue() { return $this->v; } public function setValue($v) { $this->v = $v; } public function getType() { return 'internal'; } };
$values['sTelemetryLevel'] = $value('default');
$values['sSystemID'] = $value('cypress-telemetry');
$values['sInstallDataProfile'] = $value('production');
$values['sTelemetryLifecycleVersion'] = $value('');
$values['sTelemetryHeartbeatDate'] = $value(gmdate('Y-m-d'));
$configs->setValue(null, $values);
$idPath = sys_get_temp_dir() . '/cypress-telemetry-' . bin2hex(random_bytes(8)) . '.php';
(new \ReflectionProperty(\ChurchCRM\Utils\SystemIdentity::class, 'path'))->setValue(null, $idPath);
$GLOBALS['captures'] = [];
$capture = new \ReflectionMethod(TelemetryService::class, 'capture');
TelemetryService::syncLifecycle(static fn ($event, $properties) => $capture->invoke(null, $event, $properties));
@unlink($idPath);
@unlink($fixtures . '/registry.json');
@rmdir($fixtures);
\ChurchCRM\Utils\InstallCache::forget('plugin-registry');
echo json_encode($GLOBALS['captures']);`;
    const command = `php -r 'eval(base64_decode(\"${btoa(script)}\"));'`;
    return cy.shell(`if [ "$GITHUB_ACTIONS" = "true" ]; then
        docker compose -f docker/docker-compose.yaml -f docker/docker-compose.parallel.yaml exec -T -w /home/ChurchCRM "webserver-$DEPLOYMENT" ${command}
    else
        ${command}
    fi`).then(({ stdout }) => JSON.parse(stdout).find((capture) => capture.event === "install_observed"));
}

describe("Lifecycle telemetry with an unavailable approved plugin registry", () => {
    it("omits plugin properties when the registry cannot be decoded", () => {
        lifecycleCapture("not json").then((event) => {
            expect(event, "install_observed event").to.exist;
            expect(event.properties).not.to.have.any.keys("plugins_installed", "plugins_active", "plugins_custom_count");
        });
    });

    it("keeps plugin properties when the registry is valid but empty", () => {
        lifecycleCapture(JSON.stringify({ plugins: [] })).then((event) => {
            expect(event, "install_observed event").to.exist;
            expect(event.properties).to.include.keys("plugins_installed", "plugins_active", "plugins_custom_count");
            expect(event.properties.plugins_installed).to.deep.eq([]);
        });
    });
});

describe("Admin chooses whether to share page usage", () => {
    const original = {};
    const keys = ["sTelemetryLevel", "sTelemetryAskedVersion", "sTelemetryLifecycleVersion"];

    before(() => {
        keys.forEach((key) => cy.getSystemConfig(key).then((value) => { original[key] = value; }));
    });

    after(() => {
        keys.forEach((key) => cy.restoreSystemConfig(key, original[key]));
    });

    it("persists the single toggle; both tiers send errors and only Full sends page views", () => {
        cy.setSystemConfig("sTelemetryLevel", "default");
        cy.setupAdminSession();
        const events = [];
        const scripts = [];
        cy.intercept("https://us.i.posthog.com/**", async (request) => {
            if (/\/(e|batch)(\/|\?)/.test(request.url)) {
                events.push(...await captureEvents(request));
                request.reply({ statusCode: 200, body: "Ok" });
            } else {
                request.reply({ statusCode: 200, body: { capturePerformance: { web_vitals: true } } });
            }
        });
        cy.readFile("node_modules/posthog-js/dist/exception-autocapture.js").then((body) => {
            cy.intercept("https://us-assets.i.posthog.com/**", (request) => {
                scripts.push(request.url);
                if (request.url.includes("exception-autocapture")) {
                    request.reply({ statusCode: 200, headers: { "content-type": "application/javascript" }, body });
                } else {
                    request.reply({ statusCode: 200, body: { capturePerformance: { web_vitals: true } } });
                }
            });
        });
        // Only the browser response leaves test mode; the server stays isolated from PostHog.
        cy.intercept("GET", "**/admin/system/debug", (request) => {
            request.continue((response) => {
                response.body = response.body.replaceAll('"install_profile":"test"', '"install_profile":"production"');
            });
        });
        cy.on("uncaught:exception", (error) => {
            if (error.message.includes("Telemetry verification probe")) return false;
        });
        const assertException = (level) => {
            cy.window().should((win) => {
                expect(win.onerror?.__POSTHOG_INSTRUMENTED__, "PostHog onerror wrapper").to.eq(true);
            });
            cy.window().then((win) => {
                events.length = 0;
                const message = `Telemetry verification probe ${level}`;
                const error = new win.Error(message);
                // Keep the probe stack on an application URL.
                error.stack = `Error: ${message}\n    at telemetryProbe (${win.location.origin}/people/person/%31%32%33:1:1)`;
                win.onerror(message, win.location.href, 1, 1, error);
            });
            cy.wrap(null, { timeout: 15000 }).should(() => {
                const exception = events.find((event) => event.event === "$exception");
                expect(exception, `browser exception at ${level}`).to.exist;
                expect(exception.properties).to.include.keys("crm_version", "php_version", "database_version", "locale", "install_path_type");
                expect(exception.properties.$exception_list[0].stacktrace.frames[0].filename).to.eq("/people/person/{id}");
                expect(events.map((event) => event.event)).not.to.include("$web_vitals");
                expect(scripts.some((url) => url.includes("web-vitals"))).to.eq(false);
            });
            serverCaptures(level).then((captures) => {
                const logs = captures.filter((capture) => capture.event === "log_error");
                const roleDenial = logs.find((capture) => capture.properties.message === "User lacks required role");
                logs.filter((capture) => capture !== roleDenial).forEach((capture) => {
                    expect(capture.properties).not.to.have.property("route");
                    expect(capture.properties).not.to.have.any.keys("route_pattern", "required_role", "role_flags");
                    expect(capture.properties).to.include({ exception_class: "DateMalformedStringException", exception_file: "src/ChurchCRM/Utils/MiscUtils.php" });
                    expect(capture.properties.exception_line).to.be.a("number");
                    expect(capture.properties.exception_trace).to.match(/^src\/ChurchCRM\/Utils\/MiscUtils\.php:\d+/);
                    expect(JSON.stringify(capture)).not.to.match(/personId|private@example|private-token|%31%32%33|2010-13-45/);
                });
                if (level === "default") {
                    expect(roleDenial?.properties).to.include({
                        level: "Warning",
                        route_pattern: "/api/groups/{id}",
                        required_role: "Admin",
                    });
                    expect(roleDenial.properties.role_flags).to.include({ isAdmin: false, isFinance: false, isEditRecords: true });
                    Object.values(roleDenial.properties.role_flags).forEach((flag) => expect(flag).to.be.a("boolean"));
                    expect(roleDenial.properties).not.to.have.any.keys("path", "user", "username", "user_id");
                    expect(JSON.stringify(roleDenial)).not.to.match(/92837465|telemetry-private-user/);
                }
                expect(captures.map((capture) => capture.event)).to.deep.eq(level === "full" ? ["page_view", "log_error", "log_error", "log_error", "heartbeat"] : ["log_error", "log_error", "log_error", "log_error", "heartbeat"]);
                const heartbeat = captures.find((capture) => capture.event === "heartbeat");
                expect(heartbeat.properties.memory_limit_mb).to.eq(level === "default" ? 128 : -1);
            });
        };
        cy.on("window:before:load", (win) => {
                // PostHog's bot filter blocks the Cypress user agent before any capture.
                Object.defineProperty(win.navigator, "userAgent", { value: win.navigator.userAgent.replace(/Cypress\/[\d.]+/gi, "").replace(/HeadlessChrome/g, "Chrome") });
                Object.defineProperty(win.navigator, "webdriver", { value: false });
                Object.defineProperty(win.navigator, "userAgentData", { value: undefined });
        });
        cy.visit("/admin/system/debug#telemetry");
        cy.get("#telemetry input").should("have.length", 1);
        cy.get("#telemetry-page-usage").should("not.be.checked");
        cy.get("#telemetry").contains("Default");
        cy.get("#telemetry").contains("Share which pages are used");
        assertException("default");
        cy.get("#telemetry-page-usage").check();
        cy.get("#telemetry-page-usage").should("be.checked").and("not.be.disabled");
        cy.get("#telemetry").contains("Full");
        cy.request("/admin/api/system/config/sTelemetryLevel").its("body.value").should("eq", "full");
        assertException("full");
        cy.get("#telemetry-page-usage").uncheck();
        cy.get("#telemetry-page-usage").should("not.be.checked").and("not.be.disabled");
        cy.request("/admin/api/system/config/sTelemetryLevel").its("body.value").should("eq", "default");
        cy.reload();
        cy.get("#telemetry-page-usage").should("not.be.checked");
    });

    it("maps old and unknown consent values to active Default", () => {
        ["none", "install", "errors", "warnings", "invalid", undefined].forEach((level) => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/telemetry-consent", { level }, 200);
            cy.getSystemConfig("sTelemetryLevel").should("eq", "default");
        });
        cy.getSystemConfig("sTelemetryAskedVersion").should("not.be.empty");
    });

    it("keeps Default active when the admin declines page usage", () => {
        cy.setSystemConfig("sTelemetryLevel", "default");
        cy.setSystemConfig("sTelemetryAskedVersion", "");
        cy.setupAdminSession();
        cy.visit("/admin/");
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="telemetry-consent"] .js-telemetry-decline').click({ force: true });
        cy.get('[data-notification-id="telemetry-consent"]').should("not.exist");
        cy.request("/admin/api/system/config/sTelemetryLevel").its("body.value").should("eq", "default");
        cy.reload();
        cy.get('[data-notification-id="telemetry-consent"]').should("not.exist");
        cy.window().its("CRM.telemetry.install_profile").should("eq", "test");
    });

    it("enables page usage from the notification center toggle", () => {
        cy.setSystemConfig("sTelemetryLevel", "default");
        cy.setSystemConfig("sTelemetryAskedVersion", "");
        cy.setupAdminSession();
        cy.visit("/admin/");
        cy.get("#notificationCenterMenu").click();
        cy.get("#telemetry-consent-toggle").should("not.be.checked").check({ force: true });
        cy.get('[data-notification-id="telemetry-consent"]').should("not.exist");
        cy.request("/admin/api/system/config/sTelemetryLevel").its("body.value").should("eq", "full");
    });

    it("denies non-admin changes", () => {
        cy.setSystemConfig("sTelemetryLevel", "default");
        cy.makePrivateUserAPICall("POST", "/admin/api/system/telemetry-consent", { level: "full" }, 403);
        cy.getSystemConfig("sTelemetryLevel").should("eq", "default");
    });
});
