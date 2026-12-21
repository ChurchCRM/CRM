/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

const extractCsrf = (html) => html.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];

const postForm = (url, body, formPage = url) =>
    cy.request(formPage).then((page) =>
        cy.request({
            method: "POST",
            url,
            form: true,
            followRedirect: false,
            body: { csrf_token: extractCsrf(page.body), ...body },
        }),
    );

const taken = (number) => `Buyer number ${number} is already taken in this fundraiser.`;

describe("Fundraiser buyer numbers stay unique when saves arrive at once", () => {
    let fundraiserId;

    const paddles = () =>
        cy.request(`/fundraiser/${fundraiserId}/paddle-numbers`).then((page) =>
            [...page.body.matchAll(/paddle-numbers\/editor\/(\d+)">\s*(\d+)\s*<\/a>/g)].map((match) => ({
                id: match[1],
                number: Number(match[2]),
            })),
        );

    const numbers = () => paddles().then((rows) => rows.map((row) => row.number).sort((a, b) => a - b));

    const editorSave = (num, perId) => ({
        url: absoluteUrl(`/fundraiser/${fundraiserId}/paddle-numbers/editor`),
        body: { Num: String(num), PerID: String(perId), PaddleNumSubmit: "Save" },
    });

    beforeEach(() => {
        cy.setupStandardSession();
        cy.request("POST", "/api/fundraisers", { title: `Buyer number race ${Date.now()}`, goalAmount: 100 }).then((res) => {
            fundraiserId = res.body.fundraiser.id;
        });
    });

    afterEach(() => {
        if (!fundraiserId) {
            return;
        }
        cy.setupStandardSession();
        cy.request(`/fundraiser/editor/${fundraiserId}`).then((page) => {
            [...page.body.matchAll(/donated-items\/(\d+)\/delete/g)].forEach(([, itemId]) =>
                postForm(`/fundraiser/${fundraiserId}/donated-items/${itemId}/delete`, {}, `/fundraiser/editor/${fundraiserId}`),
            );
        });
        paddles().then((rows) =>
            rows.forEach(({ id }) =>
                postForm(`/fundraiser/${fundraiserId}/paddle-numbers/${id}/delete`, {}, `/fundraiser/${fundraiserId}/paddle-numbers`),
            ),
        );
        cy.request({ method: "DELETE", url: `/api/fundraisers/${fundraiserId}` });
    });

    it("gives each donor one buyer number when two Add Donors runs arrive at once", () => {
        ["2", "3"].forEach((donor, index) =>
            postForm(`/fundraiser/${fundraiserId}/donated-items/editor`, {
                Item: `D${index}`,
                Title: `Donated by ${donor}`,
                Donor: donor,
                Buyer: "0",
                SellPrice: "",
                DonatedItemSubmit: "Save",
            }),
        );

        cy.readEnv("admin.api.key").then((apiKey) => {
            const addDonors = { url: absoluteUrl(`/fundraiser/${fundraiserId}/donors`), body: {} };
            cy.task("fundraiser:paddleWritesTogether", { fundraiserId, apiKey, requests: [addDonors, addDonors] }).then((responses) => {
                expect(responses.map(({ status }) => status)).to.deep.equal([302, 302]);
            });
        });

        numbers().should("deep.equal", [1, 2]);
    });

    it("keeps a buyer number with one buyer when two saves claim it at once", () => {
        cy.readEnv("admin.api.key").then((apiKey) => {
            cy.task("fundraiser:paddleWritesTogether", {
                fundraiserId,
                apiKey,
                requests: [editorSave(5, 2), editorSave(5, 3)],
            }).then((responses) => {
                const refused = responses.filter(({ page }) => page.includes(taken(5)));
                expect(refused).to.have.length(1);
                expect(refused[0].location).to.match(new RegExp(`/fundraiser/${fundraiserId}/paddle-numbers/editor$`));
            });
        });

        numbers().should("deep.equal", [5]);
    });

    it("refuses a save when another writer takes its number while the save runs", () => {
        cy.readEnv("admin.api.key").then((apiKey) => {
            cy.task("fundraiser:paddleWrittenDuringSave", {
                fundraiserId,
                number: 7,
                personId: 4,
                apiKey,
                request: editorSave(7, 6),
            }).then((result) => {
                expect(result.waited).to.equal(true);
                expect(result.location).to.match(new RegExp(`/fundraiser/${fundraiserId}/paddle-numbers/editor$`));
                expect(result.page).to.include(taken(7));
            });
        });

        numbers().should("deep.equal", [7]);
    });
});
