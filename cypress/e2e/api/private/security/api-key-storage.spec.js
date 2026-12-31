/// <reference types="cypress" />

import { PERSONAS, personaNames } from "../../../../support/personas-data";

// email-only-staff (user 915) has no key any config depends on; login and regeneration rotate it.
const { username, password } = PERSONAS["email-only-staff"].login;
const probeUrl = "/api/person/915";

const statusWithKey = (key) =>
    cy
        .request({ method: "GET", url: probeUrl, headers: { "x-api-key": key }, failOnStatusCode: false, withCredentials: false })
        .its("status");

const login = () =>
    cy
        .request({ method: "POST", url: "/api/public/user/login", body: { userName: username, password }, withCredentials: false })
        .then((resp) => {
            expect(resp.status).to.eq(200);
            return resp.body.apiKey;
        });

const storedKeyRow = () =>
    cy
        .dbQuery("SELECT usr_apiKey AS stored, usr_apiKeyPrefix AS prefix, usr_apiKeyExpiresAt AS expiresAt, usr_apiKeyLastUsedAt AS lastUsedAt FROM user_usr WHERE usr_UserName = ?", [username])
        .then(({ rows, error }) => {
            expect(error).to.eq(null);
            expect(rows).to.have.length(1);
            return rows[0];
        });

describe("API keys: stored hashed, shown once", () => {
    it("regenerating returns a key that works once, revokes the old key and stores only a hash", () => {
        login().then((oldKey) => {
            cy.makePrivateAPICall(oldKey, "POST", "/api/user/915/apikey/regen", null, 200).then(({ body }) => {
                const newKey = body.apiKey;
                expect(newKey).to.be.a("string").and.have.length.greaterThan(8);
                expect(newKey).not.to.eq(oldKey);

                statusWithKey(newKey).should("eq", 200);
                statusWithKey(oldKey).should("eq", 401);

                storedKeyRow().then(({ stored, prefix }) => {
                    expect(stored).not.to.eq(newKey);
                    expect(stored).not.to.contain(newKey);
                    expect(prefix).to.eq(newKey.slice(0, 8));
                    statusWithKey(stored).should("eq", 401);
                });
            });
        });
    });

    it("login returns a fresh working key that is not what the database holds", () => {
        login().then((firstKey) => {
            statusWithKey(firstKey).should("eq", 200);
            storedKeyRow().then(({ stored, prefix }) => {
                expect(stored).not.to.eq(firstKey);
                expect(prefix).to.eq(firstKey.slice(0, 8));
            });
        });
    });

    it("a second login revokes the key from the first login", () => {
        login().then((firstKey) => {
            login().then((secondKey) => {
                expect(secondKey).not.to.eq(firstKey);
                statusWithKey(firstKey).should("eq", 401);
                statusWithKey(secondKey).should("eq", 200);
            });
        });
    });

    it("a database dump holds no usable API keys", () => {
        login().then((issuedKey) => {
            const configuredKeyNames = personaNames.map((name) => PERSONAS[name].apiKey).filter(Boolean);
            cy.env(configuredKeyNames).then((env) => {
                const configuredKeys = configuredKeyNames.map((name) => env[name]).filter(Boolean);
                expect(configuredKeys).to.not.be.empty;

                cy.dbQuery("SELECT usr_apiKey AS stored, usr_apiKeyPrefix AS prefix FROM user_usr WHERE usr_apiKey IS NOT NULL OR usr_apiKeyPrefix IS NOT NULL").then(
                    ({ rows, error }) => {
                        expect(error).to.eq(null);
                        expect(rows.length).to.be.greaterThan(1);

                        const dumpValues = rows.flatMap(({ stored, prefix }) => [stored, prefix]).filter(Boolean);
                        [issuedKey, ...configuredKeys].forEach((plainKey) => expect(dumpValues).not.to.include(plainKey));

                        dumpValues.forEach((value) => statusWithKey(value).should("eq", 401));
                    },
                );
            });
        });
    });

    it("enforces optional expiry and records last-used time on authenticated requests", () => {
        const futureDate = "2099-12-31";
        login().then((seedKey) => {
            cy.makePrivateAPICall(seedKey, "POST", "/api/user/915/apikey/regen", { expiresAt: futureDate }, 200).then(({ body }) => {
                const key = body.apiKey;
                expect(body.expiresAt).to.eq(futureDate);

                storedKeyRow().then(({ expiresAt, lastUsedAt }) => {
                    expect(expiresAt).to.not.eq(null);
                    expect(lastUsedAt).to.eq(null);
                });

                statusWithKey(key).should("eq", 200);
                storedKeyRow().then(({ lastUsedAt }) => {
                    expect(lastUsedAt).to.not.eq(null);
                });

                cy.dbQuery("UPDATE user_usr SET usr_apiKeyExpiresAt = '2000-01-01 00:00:00', usr_apiKeyLastUsedAt = NULL WHERE usr_UserName = ?", [username]).then(({ error }) => {
                    expect(error).to.eq(null);
                });
                statusWithKey(key).should("eq", 401);
                storedKeyRow().then(({ lastUsedAt }) => {
                    expect(lastUsedAt).to.eq(null);
                });
            });
        });
    });

    it("prevents an expiring API key from extending its own lifetime", () => {
        login().then((seedKey) => {
            cy.makePrivateAPICall(seedKey, "POST", "/api/user/915/apikey/regen", { expiresAt: "2099-06-01" }, 200).then(({ body }) => {
                const expiringKey = body.apiKey;
                cy.makePrivateAPICall(expiringKey, "POST", "/api/user/915/apikey/regen", { expiresAt: "2099-12-31" }, 403);

                cy.makePrivateAPICall(expiringKey, "POST", "/api/user/915/apikey/regen", {}, 200).then(({ body: rotated }) => {
                    expect(rotated.expiresAt).to.eq("2099-06-01");
                    statusWithKey(rotated.apiKey).should("eq", 200);
                });
            });
        });
    });

    it("rejects past or invalid expiry dates on regenerate", () => {
        login().then((key) => {
            cy.makePrivateAPICall(key, "POST", "/api/user/915/apikey/regen", { expiresAt: "2000-01-01" }, 400);
            cy.makePrivateAPICall(key, "POST", "/api/user/915/apikey/regen", { expiresAt: "not-a-date" }, 400);
            statusWithKey(key).should("eq", 200);
        });
    });

    it("revokes an API key without changing the account password", () => {
        login().then((key) => {
            cy.makePrivateAPICall(key, "POST", "/api/user/915/apikey/revoke", null, 200);
            statusWithKey(key).should("eq", 401);

            storedKeyRow().then(({ stored, prefix, expiresAt, lastUsedAt }) => {
                expect(stored).to.eq(null);
                expect(prefix).to.eq(null);
                expect(expiresAt).to.eq(null);
                expect(lastUsedAt).to.eq(null);
            });

            login().then((freshKey) => {
                expect(freshKey).to.be.a("string").and.have.length.greaterThan(8);
                statusWithKey(freshKey).should("eq", 200);
            });
        });
    });
});
