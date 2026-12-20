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
        .dbQuery("SELECT usr_apiKey AS stored, usr_apiKeyPrefix AS prefix FROM user_usr WHERE usr_UserName = ?", [username])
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
});
