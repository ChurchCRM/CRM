/// <reference types="cypress" />

// PHP captures run after the response, outside Cypress's browser network interceptor.
function updateNoticeCaptures(profile) {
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
$configs = new \ReflectionProperty(\ChurchCRM\dto\SystemConfig::class, 'configs');
$values = $configs->getValue();
$value = static fn ($v) => new class($v) { public function __construct(private string $v) {} public function getValue() { return $this->v; } public function setValue($v) { $this->v = $v; } public function getType() { return 'internal'; } };
$values['sTelemetryLevel'] = $value('default');
$values['sSystemID'] = $value('cypress-telemetry');
$values['sInstallDataProfile'] = $value('${profile}');
$configs->setValue(null, $values);
$idPath = sys_get_temp_dir() . '/cypress-telemetry-' . bin2hex(random_bytes(8)) . '.php';
(new \ReflectionProperty(\ChurchCRM\Utils\SystemIdentity::class, 'path'))->setValue(null, $idPath);
$GLOBALS['captures'] = [];
TelemetryService::captureUpdateNoticeShown('99.0.0', true);
TelemetryService::captureUpdateNoticeShown('99.0.0', false);
TelemetryService::captureUpdateNoticeClicked('99.0.0', true, 'upgrade');
TelemetryService::captureUpdateNoticeClicked('99.0.0', false, 'release_notes');
TelemetryService::captureUpdateNoticeClicked('99.0.0', false, 'elsewhere');
@unlink($idPath);
echo json_encode($GLOBALS['captures']);`;
    const command = `php -r 'eval(base64_decode("${btoa(script)}"));'`;
    return cy.shell(`if [ "$GITHUB_ACTIONS" = "true" ]; then
        docker compose -f docker/docker-compose.yaml -f docker/docker-compose.parallel.yaml exec -T -w /home/ChurchCRM "webserver-$DEPLOYMENT" ${command}
    else
        ${command}
    fi`).then(({ stdout }) => JSON.parse(stdout));
}

describe("Update notice telemetry events", () => {
    it("sends shown and clicked with the viewer role and no personal data", () => {
        updateNoticeCaptures("production").then((captures) => {
            const summary = captures.map(({ event, properties }) => [
                event,
                properties.available_version,
                properties.is_admin,
                properties.target,
            ]);
            expect(summary).to.deep.equal([
                ["update_notice_shown", "99.0.0", true, undefined],
                ["update_notice_shown", "99.0.0", false, undefined],
                ["update_notice_clicked", "99.0.0", true, "upgrade"],
                ["update_notice_clicked", "99.0.0", false, "release_notes"],
            ]);
            captures.forEach(({ properties }) => {
                expect(properties).not.to.have.any.keys("user_id", "email", "person_id", "user_name");
                expect(properties.$process_person_profile).to.equal(false);
            });
        });
    });

    it("sends nothing from a demo install", () => {
        updateNoticeCaptures("demo").then((captures) => expect(captures).to.deep.equal([]));
    });
});
