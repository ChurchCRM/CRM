/// <reference types="cypress" />

import { pdfPages } from "../../../support/pdf-text";
import { absoluteUrl } from "../../../support/urls";

// mm from the top left of a folded Letter page that a #10 window (1 1/8 x 4 1/2 in, 7/8 in from the left, 1/2 in up) shows.
const ALWAYS = { top: 63.5, bottom: 80.4, left: 22.2, right: 111.1 };
const WINDOW_LOWEST = 92.1;
const CAP = 2.8; // 11pt capital height, mm
const DESCENT = 1; // 11pt descender, mm
const TITLE_CAP = 4.3; // 17pt

const mmFromTop = (y) => ((792 - y) * 25.4) / 72;
const mmFromLeft = (x) => (x * 25.4) / 72;
const LETTERHEAD_URL = "/admin/api/system/letterhead";
const CAMPBELL = 1;

const setEnvelope = (familyId, envelope) => {
    cy.freshAdminFormLogin({ enabled: true });
    cy.request("/finance/envelopes").then(({ body: page }) => {
        const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
        cy.request({ method: "POST", url: "/finance/envelopes", form: true, body: { csrf_token: token, action: "save", [`envelopes[${familyId}]`]: String(envelope) } });
    });
};

const letterFirstPages = () =>
    cy
        .request({ url: "/finance/reports/giving-statements/download?DateStart=2000-01-01&DateEnd=2030-12-31&datetype=Payment", encoding: "binary" })
        .then((response) => pdfPages(response.body))
        .then((pages) => pages.filter((items) => items.some(({ text }) => text === "Giving Statement")));

const expectWindowLayout = (items) => {
    const title = items.findIndex(({ text }) => text === "Giving Statement");
    const above = items.slice(0, title);
    const address = above.filter(({ text, y }) => text !== undefined && mmFromTop(y) > ALWAYS.top);
    expect(address.length, "address lines").to.be.at.least(2);
    const addressTop = Math.min(...address.map(({ y, scale }) => mmFromTop(y) - CAP * scale));
    address.forEach(({ text, x, y, scale }) => {
        expect(mmFromTop(y) - CAP * scale, `top of "${text}"`).to.be.at.least(ALWAYS.top);
        expect(mmFromTop(y) + DESCENT * scale, `bottom of "${text}"`).to.be.at.most(ALWAYS.bottom);
        expect(mmFromLeft(x), `left of "${text}"`).to.be.within(ALWAYS.left, ALWAYS.right);
    });
    above
        .filter((item) => !address.includes(item))
        .forEach(({ text, y, height }) => {
            const bottom = text === undefined ? mmFromTop(y) : mmFromTop(y) + DESCENT;
            expect(bottom, `letterhead ${text ?? `image ${height}pt tall`}`).to.be.below(addressTop);
        });
    expect(mmFromTop(items[title].y) - TITLE_CAP, "top of the title").to.be.at.least(WINDOW_LOWEST);
    return address.map(({ text }) => text);
};

describe("Giving statement in a #10 window envelope", () => {
    let savedLetterhead = null;
    let savedEnvelopes;

    before(() => {
        cy.makePrivateAdminAPICall("GET", LETTERHEAD_URL, null, 200).then(({ body }) => {
            if (body.hasLetterhead) {
                cy.request({ url: absoluteUrl(body.url), encoding: "base64" }).then((image) => {
                    savedLetterhead = image.body;
                });
            }
        });
        cy.getSystemConfig("bUseDonationEnvelopes").then((value) => {
            savedEnvelopes = value;
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        setEnvelope(CAMPBELL, 0);
        cy.setSystemConfig("bUseDonationEnvelopes", savedEnvelopes);
        if (savedLetterhead !== null) {
            cy.makePrivateAdminAPICall("POST", LETTERHEAD_URL, { imgBase64: `data:image/png;base64,${savedLetterhead}` }, 200);
        } else {
            cy.makePrivateAdminAPICall("DELETE", LETTERHEAD_URL, null, 200);
        }
    });

    it("prints every family's address inside the window, under the church address letterhead", () => {
        cy.makePrivateAdminAPICall("DELETE", LETTERHEAD_URL, null, 200);
        setEnvelope(CAMPBELL, 4831);
        cy.setSystemConfig("bUseDonationEnvelopes", "1");
        letterFirstPages().then((pages) => {
            expect(pages.length).to.be.at.least(2);
            const addresses = pages.map(expectWindowLayout);
            expect(addresses.some((lines) => lines.includes("Envelope: 4831")), "the envelope number line").to.equal(true);
        });
    });

    it("keeps a tall uploaded letterhead image above the window", () => {
        cy.setSystemConfig("bUseDonationEnvelopes", "0");
        cy.document().then((doc) => {
            const canvas = doc.createElement("canvas");
            canvas.width = 1700;
            canvas.height = 600;
            const context = canvas.getContext("2d");
            context.fillStyle = "#2a4f8a";
            context.fillRect(0, 0, canvas.width, canvas.height);
            cy.makePrivateAdminAPICall("POST", LETTERHEAD_URL, { imgBase64: canvas.toDataURL("image/png") }, 200);
        });
        letterFirstPages().then((pages) => {
            expect(pages.length).to.be.at.least(2);
            pages.forEach((items) => {
                expect(items.some(({ image }) => image), "letterhead image").to.equal(true);
                expectWindowLayout(items);
            });
        });
    });
});
