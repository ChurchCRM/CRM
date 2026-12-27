/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

const REFUSED = "The buyer has no buyer number in this fundraiser. Add them to the buyer list, then record the sale.";
const HOLDER = "2";
const OTHER = "3";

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

describe("Fundraiser sales keep a valid buyer number through the save", () => {
    let fundraiserId;
    let paddleId;
    let itemId;

    const itemIds = () =>
        cy
            .request(`/fundraiser/editor/${fundraiserId}`)
            .then((page) => [...page.body.matchAll(/donated-items\/(\d+)\/delete/g)].map((match) => match[1]));

    const paddleIds = () =>
        cy
            .request(`/fundraiser/${fundraiserId}/paddle-numbers`)
            .then((page) => [...page.body.matchAll(/paddle-numbers\/editor\/(\d+)"/g)].map((match) => match[1]));

    const batchWinner = (buyer, price) => ({
        url: absoluteUrl(`/fundraiser/${fundraiserId}/batch-winner`),
        body: { Item0: String(itemId), Paddle0: buyer, SellPrice0: price, EnterWinners: "Enter Winners" },
    });

    const itemEditorSave = (buyer, price) => ({
        url: absoluteUrl(`/fundraiser/${fundraiserId}/donated-items/editor/${itemId}`),
        body: { Item: "R1", Title: "Pie basket", Buyer: buyer, SellPrice: price, DonatedItemSubmit: "Save" },
    });

    const saleRow = () => {
        cy.visit(`/fundraiser/view/${fundraiserId}`);
        return cy.contains("tr", "Pie basket");
    };

    beforeEach(() => {
        cy.setupStandardSession();
        cy.request("POST", "/api/fundraisers", { title: `Sale buyer race ${Date.now()}`, goalAmount: 100 }).then((res) => {
            fundraiserId = res.body.fundraiser.id;
            postForm(`/fundraiser/${fundraiserId}/paddle-numbers/editor`, { Num: "1", PerID: HOLDER, PaddleNumSubmit: "Save" }).then(
                (saved) => {
                    paddleId = Number(saved.headers.location.match(/\/editor\/(\d+)$/)[1]);
                },
            );
            postForm(`/fundraiser/${fundraiserId}/donated-items/editor`, {
                Item: "R1",
                Title: "Pie basket",
                Buyer: "0",
                SellPrice: "",
                DonatedItemSubmit: "Save",
            });
            itemIds().then(([id]) => {
                itemId = Number(id);
            });
        });
    });

    afterEach(() => {
        if (!fundraiserId) {
            return;
        }
        cy.setupStandardSession();
        itemIds().then((ids) =>
            ids.forEach((id) =>
                postForm(`/fundraiser/${fundraiserId}/donated-items/${id}/delete`, {}, `/fundraiser/editor/${fundraiserId}`),
            ),
        );
        paddleIds().then((ids) =>
            ids.forEach((id) =>
                postForm(`/fundraiser/${fundraiserId}/paddle-numbers/${id}/delete`, {}, `/fundraiser/${fundraiserId}/paddle-numbers`),
            ),
        );
        cy.request({ method: "DELETE", url: `/api/fundraisers/${fundraiserId}` });
    });

    it("refuses a Batch Winner Entry sale when the buyer's number is removed while it saves", () => {
        cy.readEnv("admin.api.key").then((apiKey) => {
            cy.task("fundraiser:paddleChangedDuringSale", {
                fundraiserId,
                paddleId,
                apiKey,
                request: batchWinner(HOLDER, "40"),
            }).then((result) => {
                expect(result.waited).to.equal(true);
                expect(result.location).to.match(new RegExp(`/fundraiser/${fundraiserId}/batch-winner$`));
                expect(result.page).to.include(REFUSED);
            });
        });

        saleRow().should("contain.text", "Unsold");
    });

    it("refuses a Donated Item Editor sale when the buyer's number is reassigned while it saves", () => {
        cy.readEnv("admin.api.key").then((apiKey) => {
            cy.task("fundraiser:paddleChangedDuringSale", {
                fundraiserId,
                paddleId,
                reassignTo: Number(OTHER),
                apiKey,
                request: itemEditorSave(HOLDER, "25"),
            }).then((result) => {
                expect(result.waited).to.equal(true);
                expect(result.location).to.match(new RegExp(`/donated-items/editor/${itemId}$`));
                expect(result.page).to.include(REFUSED);
            });
        });

        saleRow().should("contain.text", "Unsold");
    });

    it("records a sale to a registered buyer, and keeps its buyer and price when staff later remove the number", () => {
        postForm(`/fundraiser/${fundraiserId}/batch-winner`, {
            Item0: String(itemId),
            Paddle0: HOLDER,
            SellPrice0: "40",
            EnterWinners: "Enter Winners",
        }).then((post) => {
            expect(post.headers.location).to.match(new RegExp(`/fundraiser/editor/${fundraiserId}$`));
        });
        saleRow().should("contain.text", "Sold").and("not.contain.text", "Unsold").and("contain.text", "40.00");

        postForm(`/fundraiser/${fundraiserId}/paddle-numbers/${paddleId}/delete`, {}, `/fundraiser/${fundraiserId}/paddle-numbers`);

        saleRow().should("contain.text", "Unassigned").and("contain.text", "40.00");
    });
});
