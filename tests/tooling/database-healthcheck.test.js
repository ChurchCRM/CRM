const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const { test } = require("node:test");

const DOCKER_DIR = resolve(__dirname, "../../docker");

const COMPOSE_FILES = [
    "docker-compose.yaml",
    "docker-compose.parallel.yaml",
    "docker-compose.mysql.yaml",
];

function parseDatabaseServices(content) {
    const lines = content.replace(/^\uFEFF/, "").replaceAll("\r\n", "\n").split("\n");
    const services = [];
    let inServices = false;
    let current = null;
    let inHealthcheck = false;

    for (const line of lines) {
        if (/^services:\s*$/.test(line)) {
            inServices = true;
            continue;
        }
        if (!inServices || /^\s*#/.test(line) || line.trim() === "") {
            continue;
        }
        if (/^\S/.test(line)) {
            inServices = false;
            current = null;
            inHealthcheck = false;
            continue;
        }
        const serviceMatch = line.match(/^  ([A-Za-z0-9_-]+):\s*$/);
        if (serviceMatch) {
            current = { name: serviceMatch[1], image: "", hasHealthcheck: false, startInterval: null };
            inHealthcheck = false;
            services.push(current);
            continue;
        }
        if (!current) {
            continue;
        }
        const imageMatch = line.match(/^    image:\s*(.+?)\s*$/);
        if (imageMatch) {
            current.image = imageMatch[1];
            continue;
        }
        if (/^    healthcheck:\s*$/.test(line)) {
            current.hasHealthcheck = true;
            inHealthcheck = true;
            continue;
        }
        if (inHealthcheck && /^    \S/.test(line)) {
            inHealthcheck = false;
            continue;
        }
        if (inHealthcheck) {
            const startIntervalMatch = line.match(/^      start_interval:\s*(.+?)\s*$/);
            if (startIntervalMatch) {
                current.startInterval = startIntervalMatch[1];
            }
        }
    }

    return services.filter((service) => /mariadb|mysql/i.test(service.image));
}

test("every CI database healthcheck sets start_interval", () => {
    let checked = 0;

    for (const file of COMPOSE_FILES) {
        const content = readFileSync(resolve(DOCKER_DIR, file), "utf8");
        const dbServices = parseDatabaseServices(content);
        assert.ok(dbServices.length > 0, `${file} should define at least one database service`);

        for (const service of dbServices) {
            assert.equal(
                service.hasHealthcheck,
                true,
                `${file} service "${service.name}" must define a healthcheck`,
            );
            assert.ok(
                service.startInterval,
                `${file} service "${service.name}" must set healthcheck.start_interval`,
            );
            assert.match(
                service.startInterval,
                /^\d+s$/,
                `${file} service "${service.name}" start_interval should be in seconds (got "${service.startInterval}")`,
            );
            checked += 1;
        }
    }

    assert.equal(checked, 5, "expected 5 database services across the 3 compose files");
});

test("mariadb override inherits healthcheck from docker-compose.parallel.yaml", () => {
    const content = readFileSync(resolve(DOCKER_DIR, "docker-compose.mariadb.yaml"), "utf8");
    const dbServices = parseDatabaseServices(content);
    assert.equal(dbServices.length, 1);
    assert.equal(dbServices[0].name, "database-new-system");
    assert.equal(dbServices[0].hasHealthcheck, false);
});
