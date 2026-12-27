/// <reference types="cypress" />

import { createPersonInEditor, savePersonEditor } from "../../../../support/person-editor";

/**
 * API tests for the birthday email test-send
 *
 * Covers:
 *   POST /admin/api/admin/birthday-emails/test
 *
 * The outcome depends on the environment: 200 when the admin has an address and
 * SMTP accepts the message, 400 when the admin has no address on file, 500 when
 * sending fails. Each outcome has its own response contract.
 */
describe("Admin API Birthday Emails test-send", () => {
    it("answers with one of the documented outcomes", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/admin/birthday-emails/test",
            {},
            [200, 400, 500],
        ).then((resp) => {
            if (resp.status === 200) {
                expect(resp.body.success).to.eq(true);
                expect(resp.body.message).to.include("Test email sent to");
            } else {
                expect(resp.body.success).to.eq(false);
                expect(resp.body.message).to.be.a("string").and.not.be.empty;
            }
        });
    });
});

/**
 * Who the daily birthday run emails (#12871): like the member mailing list and cart
 * email, it skips people in an Inactive classification and people awaiting review.
 * Every send attempt writes an email-history row, so the history shows who was emailed
 * whether or not SMTP accepts the message.
 */
describe("Birthday email recipients", () => {
    const tag = `bday${Date.now()}`.slice(-10);
    const INACTIVE_CLASSIFICATION = 5;
    const configs = ["bEnableBirthdayEmails", "sLastBirthdayEmailRunDate", "iTimerJobsMinIntervalMinutes", "sInactiveClassification", "sTimeZone"];
    const original = {};
    const people = {};

    const historyRows = (personId) =>
        cy.makePrivateAdminAPICall("GET", `/api/email/log?personId=${personId}`, null, 200).its("body.rows");

    before(() => {
        configs.forEach((name) => cy.getSystemConfig(name).then((value) => (original[name] = value)));
        cy.then(() => {
            const today = new Intl.DateTimeFormat("en-US", { timeZone: original.sTimeZone || undefined, month: "numeric", day: "numeric" })
                .formatToParts(new Date())
                .reduce((parts, { type, value }) => ({ ...parts, [type]: value }), {});
            const birthday = { BirthMonth: today.month, BirthDay: today.day };
            const person = (name, Classification) =>
                createPersonInEditor({ FirstName: name, LastName: tag, Gender: 1, Classification, Email: `${name.toLowerCase()}.${tag}@example.org`, ...birthday });

            person("Active", 1).then((id) => (people.active = id));
            person("Inactive", INACTIVE_CLASSIFICATION).then((id) => (people.inactive = id));
            // Self-registration is how a person comes to need review.
            cy.request("POST", "/api/public/register/person", { firstName: "Review", lastName: tag, email: `review.${tag}@example.org`, gender: 1 })
                .its("body.Id")
                .then((id) => {
                    people.review = id;
                    savePersonEditor(id, birthday).its("status").should("eq", 302);
                });
        });
    });

    after(() => {
        cy.cleanupPeople(Object.values(people));
        configs.filter((name) => name !== "sTimeZone").forEach((name) => cy.restoreSystemConfig(name, original[name]));
    });

    it("emails an active person and skips Inactive classifications and Needs Review", () => {
        cy.setSystemConfig("sInactiveClassification", String(INACTIVE_CLASSIFICATION));
        cy.setSystemConfig("bEnableBirthdayEmails", "1");
        cy.setSystemConfig("iTimerJobsMinIntervalMinutes", "0");
        cy.setSystemConfig("sLastBirthdayEmailRunDate", "2000-01-01");
        cy.makePrivateAdminAPICall("GET", `/api/person/${people.review}`, null, 200).its("body.NeedsReview").should("eq", true);

        cy.makePrivateAdminAPICall("POST", "/api/background/timerjobs", { force: true }, 200);

        historyRows(people.active).should("have.length", 1);
        historyRows(people.inactive).should("have.length", 0);
        historyRows(people.review).should("have.length", 0);
    });
});
