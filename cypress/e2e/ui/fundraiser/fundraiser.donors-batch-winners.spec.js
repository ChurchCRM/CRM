/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

const REFUSED = "The buyer has no buyer number in this fundraiser. Add them to the buyer list, then record the sale.";

// Seed people: 2 Mathew Campbell, 4 Darren Campbell, 5 Albert Campbell, 6 Constance Hart.
const MATHEW = "2";
const DARREN = "4";
const ALBERT = "5";
const CONSTANCE = "6";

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

const idsOn = (page, pattern) =>
    cy.request(page).then((res) => [...res.body.matchAll(pattern)].map((match) => match[1]));

describe("Fundraiser chair builds the buyer list from donors and records winners in a batch", () => {
    const fundraisers = [];

    const createFundraiser = (label) =>
        cy
            .request("POST", "/api/fundraisers", { title: `${label} ${Date.now()}`, goalAmount: 500 })
            .then((res) => {
                fundraisers.push(res.body.fundraiser.id);
                return res.body.fundraiser.id;
            });

    const itemIds = (id) => idsOn(`/fundraiser/editor/${id}`, /donated-items\/(\d+)\/delete/g);

    const addItem = (id, item, title, donor = "0") =>
        itemIds(id).then((before) =>
            postForm(`/fundraiser/${id}/donated-items/editor`, {
                Item: item,
                Title: title,
                Donor: donor,
                Buyer: "0",
                SellPrice: "",
                DonatedItemSubmit: "Save",
            }).then(() => itemIds(id).then((after) => after.find((found) => !before.includes(found)))),
        );

    const addPaddle = (id, num, perId) =>
        postForm(`/fundraiser/${id}/paddle-numbers/editor`, { Num: num, PerID: perId, PaddleNumSubmit: "Save" });

    const buyerRows = (id) =>
        cy.request(`/fundraiser/${id}/paddle-numbers`).then((res) => {
            const doc = new DOMParser().parseFromString(res.body, "text/html");
            return [...doc.querySelectorAll("table tbody tr")].map((row) =>
                [...row.querySelectorAll("td")]
                    .slice(1, 3)
                    .map((cell) => cell.textContent.replace(/\s+/g, " ").trim())
                    .join(" | "),
            );
        });

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        cy.setupStandardSession();
        fundraisers.forEach((id) => {
            itemIds(id).then((ids) =>
                ids.forEach((itemId) =>
                    postForm(`/fundraiser/${id}/donated-items/${itemId}/delete`, {}, `/fundraiser/editor/${id}`),
                ),
            );
            idsOn(`/fundraiser/${id}/paddle-numbers`, /paddle-numbers\/(\d+)\/delete/g).then((ids) =>
                ids.forEach((paddleId) =>
                    postForm(`/fundraiser/${id}/paddle-numbers/${paddleId}/delete`, {}, `/fundraiser/${id}/paddle-numbers`),
                ),
            );
            cy.request({ method: "DELETE", url: `/api/fundraisers/${id}` });
        });
    });

    it("adds every item donor to the buyer list once, keeps existing buyers, and shows them after a reload", () => {
        createFundraiser("Donor buyers").then((id) => {
            addPaddle(id, "7", CONSTANCE);
            addItem(id, "A1", "Lap quilt", MATHEW);
            addItem(id, "A2", "Gift basket", DARREN);
            addItem(id, "A3", "Apple pie", MATHEW);
            addItem(id, "A4", "Wreath", CONSTANCE);
            addItem(id, "A5", "Anonymous gift");

            cy.visit(`/fundraiser/${id}/donors`);
            cy.location("pathname").should("match", new RegExp(`/fundraiser/${id}/donors$`));
            cy.contains("Add Donors to Buyer List").should("be.visible");
            cy.get('input[type="submit"][value="Add Donors to Buyer List"]').click();

            cy.location("pathname").should("match", new RegExp(`/fundraiser/${id}/paddle-numbers$`));
            cy.reload();
            cy.get("table tbody tr").should("have.length", 3);
            cy.contains("tr", "Constance Hart").should("contain.text", "7");
            cy.contains("tr", "Mathew Campbell").should("contain.text", "8");
            cy.contains("tr", "Darren Campbell").should("contain.text", "9");

            // A second run adds nobody.
            cy.visit(`/fundraiser/${id}/donors`);
            cy.get('input[type="submit"][value="Add Donors to Buyer List"]').click();
            cy.location("pathname").should("match", new RegExp(`/fundraiser/${id}/paddle-numbers$`));
            cy.get("table tbody tr").should("have.length", 3);
            buyerRows(id).should("deep.eq", ["7 | Constance Hart", "8 | Mathew Campbell", "9 | Darren Campbell"]);
        });
    });

    it("saves winners and prices from batch entry, skips rows it cannot record, and prints them on the buyer statement", () => {
        createFundraiser("Batch winners").then((id) => {
            const created = {};
            addPaddle(id, "1", MATHEW).then((saved) => {
                created.mathewPaddle = saved.headers.location.match(/\/editor\/(\d+)$/)[1];
            });
            addPaddle(id, "2", DARREN);
            addPaddle(id, "3", CONSTANCE);
            addItem(id, "A1", "Lap quilt").then((itemId) => (created.quilt = itemId));
            addItem(id, "A2", "Gift basket").then((itemId) => (created.basket = itemId));
            addItem(id, "A3", "Apple pie").then((itemId) => (created.pie = itemId));
            addItem(id, "A4", "Wreath").then((itemId) => (created.wreath = itemId));

            createFundraiser("Other fundraiser").then((otherId) =>
                addItem(otherId, "Z1", "Other fundraiser item").then((itemId) => (created.foreign = itemId)),
            );

            cy.then(() => {
                cy.visit(`/fundraiser/editor/${id}`);
                cy.contains("a", "Batch Winner Entry").click();
                cy.location("pathname").should("match", new RegExp(`/fundraiser/${id}/batch-winner$`));
                cy.get('select[name="Item0"]').select(created.quilt);
                cy.get('select[name="Paddle0"]').select(MATHEW);
                cy.get('input[name="SellPrice0"]').type("40");
                cy.get('select[name="Item1"]').select(created.basket);
                cy.get('select[name="Paddle1"]').select(DARREN);
                cy.get('input[name="SellPrice1"]').type("25.50");
                cy.get('select[name="Item2"]').select(created.wreath);
                cy.get('select[name="Paddle2"]').select(CONSTANCE);
                cy.get('input[name="SellPrice2"]').type("10");
                // No price: the row is skipped and the pie stays unsold.
                cy.get('select[name="Item3"]').select(created.pie);
                cy.get('select[name="Paddle3"]').select(MATHEW);
                cy.get('input[name="EnterWinners"]').click();

                cy.location("pathname").should("match", new RegExp(`/fundraiser/editor/${id}$`));
                cy.reload();
                cy.contains("tr", "Lap quilt").should("contain.text", "Mathew Campbell").and("contain.text", "40.00");
                cy.contains("tr", "Gift basket").should("contain.text", "Darren Campbell").and("contain.text", "25.50");
                cy.contains("tr", "Wreath").should("contain.text", "Constance Hart").and("contain.text", "10.00");
                cy.contains("tr", "Apple pie").should("not.contain.text", "Campbell").and("not.contain.text", "Hart");

                cy.visit(`/fundraiser/view/${id}`);
                cy.contains("tr", "Lap quilt").should("contain.text", "Sold").and("not.contain.text", "Unsold");
                cy.contains("tr", "Gift basket").should("contain.text", "Sold").and("not.contain.text", "Unsold");
                cy.contains("tr", "Apple pie").should("contain.text", "Unsold");
                cy.contains(".card", "Fundraising").should("contain.text", "75.50");

                cy.request({
                    url: `/fundraiser/${id}/reports/statement?paddleId=${created.mathewPaddle}`,
                    encoding: "binary",
                }).then((response) =>
                    pdfText(response.body).then((lines) => {
                        const text = lines.join(" ");
                        expect(text).to.include("Lap quilt");
                        expect(text).to.include("40.00");
                        expect(text).to.not.include("Gift basket");
                        expect(text).to.not.include("Apple pie");
                    }),
                );
            });
        });
    });

    it("refuses a whole batch when one winner holds no buyer number, and ignores an item from another fundraiser", () => {
        createFundraiser("Refused batch").then((id) => {
            const created = {};
            addPaddle(id, "1", MATHEW);
            addItem(id, "A1", "Lap quilt").then((itemId) => (created.quilt = itemId));
            addItem(id, "A2", "Gift basket").then((itemId) => (created.basket = itemId));
            createFundraiser("Other fundraiser").then((otherId) =>
                addItem(otherId, "Z1", "Other fundraiser item").then((itemId) => {
                    created.foreign = itemId;
                    created.otherId = otherId;
                }),
            );

            cy.then(() => {
                postForm(`/fundraiser/${id}/batch-winner`, {
                    Item0: created.quilt,
                    Paddle0: MATHEW,
                    SellPrice0: "40",
                    Item1: created.basket,
                    Paddle1: ALBERT,
                    SellPrice1: "25",
                    EnterWinners: "Enter Winners",
                }).then((post) => {
                    expect(post.headers.location).to.match(new RegExp(`/fundraiser/${id}/batch-winner$`));
                });
                cy.visit(`/fundraiser/${id}/batch-winner`);
                cy.contains(REFUSED).should("be.visible");
                cy.get('select[name="Paddle0"] option').then((options) => {
                    expect([...options].map((option) => option.value)).to.deep.eq(["0", MATHEW]);
                });

                cy.visit(`/fundraiser/view/${id}`);
                cy.contains("tr", "Lap quilt").should("contain.text", "Unsold");
                cy.contains("tr", "Gift basket").should("contain.text", "Unsold");

                postForm(`/fundraiser/${id}/batch-winner`, {
                    Item0: created.foreign,
                    Paddle0: MATHEW,
                    SellPrice0: "99",
                    EnterWinners: "Enter Winners",
                }).then((post) => {
                    expect(post.headers.location).to.match(new RegExp(`/fundraiser/editor/${id}$`));
                });
                cy.visit(`/fundraiser/editor/${created.otherId}`);
                cy.contains("tr", "Other fundraiser item").should("not.contain.text", "Campbell").and("not.contain.text", "99.00");
            });
        });
    });
});
