/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

const REFUSED = "The buyer has no buyer number in this fundraiser. Add them to the buyer list, then record the sale.";
const HOLDER = "2";
const NON_HOLDER = "4";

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

const itemIds = (fundraiserId) =>
    cy
        .request(`/fundraiser/editor/${fundraiserId}`)
        .then((page) => [...page.body.matchAll(/donated-items\/(\d+)\/delete/g)].map((match) => match[1]));

describe("Fundraiser chair records sales only to registered buyers", () => {
    const created = { paddles: [] };

    const addPaddle = (num, perId) =>
        postForm(`/fundraiser/${created.id}/paddle-numbers/editor`, { Num: num, PerID: perId, PaddleNumSubmit: "Save" }).then(
            (saved) => saved.headers.location.match(/\/editor\/(\d+)$/)[1],
        );

    const removePaddle = (paddleId) =>
        postForm(
            `/fundraiser/${created.id}/paddle-numbers/${paddleId}/delete`,
            {},
            `/fundraiser/${created.id}/paddle-numbers`,
        );

    const removeStalePaddle = (paddleId) =>
        removePaddle(paddleId).then(() => {
            created.paddles = created.paddles.filter((id) => id !== paddleId);
        });

    const addItem = (item, title) =>
        itemIds(created.id).then((before) =>
            postForm(`/fundraiser/${created.id}/donated-items/editor`, {
                Item: item,
                Title: title,
                Buyer: "0",
                SellPrice: "",
                DonatedItemSubmit: "Save",
            }).then((saved) => {
                expect(saved.headers.location).to.match(new RegExp(`/fundraiser/editor/${created.id}$`));
                return itemIds(created.id).then((after) => after.find((id) => !before.includes(id)));
            }),
        );

    before(() => {
        cy.setupStandardSession();
        cy.request("POST", "/api/fundraisers", { title: `Buyer paddle rule ${Date.now()}`, goalAmount: 100 }).then((res) => {
            created.id = res.body.fundraiser.id;
            addPaddle("1", HOLDER).then((paddleId) => {
                created.holderPaddle = paddleId;
                created.paddles.push(paddleId);
            });
            addItem("Q1", "Lap quilt").then((id) => {
                created.quilt = id;
            });
            addItem("B1", "Gift basket").then((id) => {
                created.basket = id;
            });
        });
    });

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        if (!created.id) {
            return;
        }
        cy.setupStandardSession();
        itemIds(created.id).then((ids) => {
            ids.forEach((itemId) =>
                postForm(`/fundraiser/${created.id}/donated-items/${itemId}/delete`, {}, `/fundraiser/editor/${created.id}`),
            );
        });
        created.paddles.forEach((paddleId) => removePaddle(paddleId));
        cy.request({ method: "DELETE", url: `/api/fundraisers/${created.id}` });
    });

    it("refuses a batch of winners when one winner's buyer number was removed, and saves none of them", () => {
        addPaddle("2", NON_HOLDER).then((stalePaddle) => {
            created.paddles.push(stalePaddle);
            cy.visit(`/fundraiser/${created.id}/batch-winner`);
            cy.get('select[name="Item0"]').select(created.quilt);
            cy.get('select[name="Paddle0"]').select(HOLDER);
            cy.get('input[name="SellPrice0"]').type("40");
            cy.get('select[name="Item1"]').select(created.basket);
            cy.get('select[name="Paddle1"]').select(NON_HOLDER);
            cy.get('input[name="SellPrice1"]').type("25");

            removeStalePaddle(stalePaddle);
            cy.get('input[name="EnterWinners"]').click();
        });

        cy.location("pathname").should("match", new RegExp(`/fundraiser/${created.id}/batch-winner$`));
        cy.contains(REFUSED).should("be.visible");

        cy.visit(`/fundraiser/view/${created.id}`);
        cy.contains("tr", "Lap quilt").should("contain.text", "Unsold");
        cy.contains("tr", "Gift basket").should("contain.text", "Unsold");
    });

    it("refuses a donated item saved with a buyer who holds no buyer number", () => {
        const editor = `/fundraiser/${created.id}/donated-items/editor/${created.basket}`;

        addPaddle("2", NON_HOLDER).then((stalePaddle) => {
            created.paddles.push(stalePaddle);
            cy.visit(editor);
            cy.get('select[name="Buyer"]').select(NON_HOLDER);
            cy.get("#SellPrice").clear().type("25");

            removeStalePaddle(stalePaddle);
            cy.get('input[name="DonatedItemSubmit"]').click();
        });

        cy.location("pathname").should("match", new RegExp(`${editor}$`));
        cy.contains(REFUSED).should("be.visible");
        cy.get("#SellPrice").should("have.value", "0.00");
        cy.get('select[name="Buyer"] option').then((options) => {
            expect([...options].map((option) => option.value)).to.deep.eq(["0", HOLDER]);
        });

        postForm(`/fundraiser/${created.id}/donated-items/editor`, {
            Item: "X1",
            Title: "Refused new item",
            Buyer: NON_HOLDER,
            SellPrice: "10",
            DonatedItemSubmit: "Save",
        }).then((post) => {
            expect(post.headers.location).to.match(new RegExp(`/fundraiser/${created.id}/donated-items/editor$`));
        });
        cy.request(`/fundraiser/editor/${created.id}`).its("body").should("not.include", "Refused new item");
    });

    it("refuses a negative buyer id on both paths, even one registered with a buyer number", () => {
        addPaddle("3", "-2").then((paddleId) => created.paddles.push(paddleId));
        postForm(`/fundraiser/${created.id}/batch-winner`, {
            Item0: created.quilt,
            Paddle0: "-2",
            SellPrice0: "15",
            EnterWinners: "Enter Winners",
        }).then((post) => {
            expect(post.headers.location).to.match(new RegExp(`/fundraiser/${created.id}/batch-winner$`));
        });
        postForm(`/fundraiser/${created.id}/donated-items/editor/${created.basket}`, {
            Item: "B1",
            Title: "Gift basket",
            Buyer: "-2",
            SellPrice: "15",
            DonatedItemSubmit: "Save",
        }).then((post) => {
            expect(post.headers.location).to.match(new RegExp(`/donated-items/editor/${created.basket}$`));
        });

        cy.visit(`/fundraiser/view/${created.id}`);
        cy.contains("tr", "Lap quilt").should("contain.text", "Unsold");
        cy.contains("tr", "Gift basket").should("contain.text", "Unsold");
    });

    it("records sales to a buyer number holder on both paths, and Raised matches the buyer statement", () => {
        cy.visit(`/fundraiser/${created.id}/batch-winner`);
        cy.get('select[name="Item0"]').select(created.quilt);
        cy.get('select[name="Paddle0"]').select(HOLDER);
        cy.get('input[name="SellPrice0"]').type("40");
        cy.get('input[name="EnterWinners"]').click();
        cy.location("pathname").should("match", new RegExp(`/fundraiser/editor/${created.id}$`));

        cy.visit(`/fundraiser/${created.id}/donated-items/editor/${created.basket}`);
        cy.get('select[name="Buyer"]').select(HOLDER);
        cy.get("#SellPrice").clear().type("25");
        cy.get('input[name="DonatedItemSubmit"]').click();
        cy.location("pathname").should("match", new RegExp(`/fundraiser/editor/${created.id}$`));

        cy.visit(`/fundraiser/view/${created.id}`);
        cy.contains("tr", "Lap quilt").should("contain.text", "Sold").and("not.contain.text", "Unsold");
        cy.contains("tr", "Gift basket").should("contain.text", "Sold").and("not.contain.text", "Unsold");
        cy.contains(".card", "Fundraising").should("contain.text", "65.00");

        cy.request({
            url: `/fundraiser/${created.id}/reports/statement?paddleId=${created.holderPaddle}`,
            encoding: "binary",
        }).then((response) =>
            pdfText(response.body).then((lines) => {
                const text = lines.join(" ");
                expect(text).to.include("Lap quilt");
                expect(text).to.include("Gift basket");
                expect(text).to.include("65.00");
            }),
        );
    });
});
