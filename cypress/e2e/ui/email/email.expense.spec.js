/// <reference types="cypress" />

import { clearTestExpenses } from "../../../support/expense-fixtures";

const recipientsKey = "sExpenseNotificationRecipientIDs";
const mailpit = (path) => cy.request({ url: `${Cypress.mailpitUrl()}/api/v1/${path}` });

const messagesTo = (address) =>
    mailpit("messages?limit=200").then((resp) => resp.body.messages.filter((m) => m.To.some((to) => to.Address === address)));

const waitForMessages = (address, count, attemptsLeft = 20) =>
    messagesTo(address).then((found) => {
        if (found.length >= count) {
            return found;
        }
        expect(attemptsLeft, `${count} message(s) to ${address}`).to.be.greaterThan(0);
        cy.wait(500);
        return waitForMessages(address, count, attemptsLeft - 1);
    });

describe("Expense request emails", () => {
    const stamp = Date.now();
    const marker = `Expense mail ${stamp}`;
    const financeAddress = `finance.${stamp}@example.com`;
    const requesterAddress = `requester.${stamp}@example.com`;
    const personIds = [];
    let savedRecipients;
    let financeId;
    let requesterId;

    const makePerson = (firstName, email) =>
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName, lastName: "Example", email } }, 201)
            .then(({ body }) => {
                personIds.push(body.person.id);
                return body.person.id;
            });

    const sendRequest = () =>
        cy.makePrivateAdminAPICall("POST", "/api/expenses", {
            personId: requesterId, date: "2026-06-18", amount: "12.34", categoryId: 1, description: marker, payTo: "Secret bank details",
        }, 201).its("body.id");

    before(() => {
        cy.getSystemConfig(recipientsKey).then((value) => { savedRecipients = value; });
        makePerson(`Fin${stamp}`, financeAddress).then((id) => { financeId = id; });
        makePerson(`Req${stamp}`, requesterAddress).then((id) => { requesterId = id; });
        cy.then(() => cy.setSystemConfig(recipientsKey, String(financeId)));
    });

    after(() => {
        cy.restoreSystemConfig(recipientsKey, savedRecipients);
        clearTestExpenses(marker);
        cy.then(() => cy.cleanupPeople(personIds));
    });

    it("emails the chosen people about a new request and the requester about each decision", () => {
        sendRequest().then((id) => {
            waitForMessages(financeAddress, 1).then(([message]) =>
                mailpit(`message/${message.ID}`).then((full) => {
                    expect(full.body.HTML).to.include(`/finance/expenses/${id}`).and.to.include("12.34");
                    expect(full.body.HTML).to.not.include("Secret bank details");
                    expect(full.body.Attachments, "attachments").to.have.length(0);
                }),
            );
            cy.makePrivateAdminAPICall("GET", `/api/expenses/${id}`, null, 200).then(({ body }) => {
                cy.makePrivateAdminAPICall("POST", `/api/expenses/${id}/actions`, { action: "return", version: body.version, reason: "Please add the date" }, 200);
            });
            waitForMessages(requesterAddress, 1).then(([message]) =>
                mailpit(`message/${message.ID}`).then((full) => {
                    expect(full.body.HTML).to.include("Please add the date").and.to.include(`/portal/expenses/${id}`);
                    expect(full.body.HTML).to.not.include("Secret bank details");
                }),
            );
        });
    });

    it("saves the decision when the requester has no email address", () => {
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: `None${stamp}`, lastName: "Example" } }, 201).then(({ body }) => {
            personIds.push(body.person.id);
            cy.makePrivateAdminAPICall("POST", "/api/expenses", {
                personId: body.person.id, date: "2026-06-18", amount: "5.00", categoryId: 1, description: marker,
            }, 201).its("body.id").then((id) => {
                cy.makePrivateAdminAPICall("GET", `/api/expenses/${id}`, null, 200).then((res) => {
                    cy.makePrivateAdminAPICall("POST", `/api/expenses/${id}/actions`, { action: "decline", version: res.body.version, reason: "Not covered" }, 200)
                        .its("body.status").should("eq", "declined");
                });
            });
        });
    });
});
