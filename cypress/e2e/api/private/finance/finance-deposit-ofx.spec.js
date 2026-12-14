/// <reference types="cypress" />

describe("Deposit OFX export", () => {
    const date = "2024-06-03";
    const amount = "123.45";
    const secondAmount = "10.00";
    const total = "133.45";
    const familyId = 9;
    const createdDeposits = [];
    let fyId;

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("writes a balanced statement that accounting software can import", () => {
        const comment = "OFX structure & escaping";
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/deposits",
            { depositType: "Bank", depositComment: comment, depositDate: date },
            200
        ).then((resp) => {
            const depositId = resp.body.Id;
            createdDeposits.push(depositId);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    FamilyID: familyId,
                    Date: date,
                    FYID: fyId,
                    schedule: "Once",
                    DepositID: depositId,
                    FundSplit: JSON.stringify([
                        { FundID: "1", Amount: Number(amount), NonDeductible: 0, Comment: "" },
                        { FundID: "2", Amount: Number(secondAmount), NonDeductible: 0, Comment: "" },
                    ]),
                },
                200
            );
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/ofx`, null, 200).then(({ body }) => {
                const content = body.content;
                expect(content).to.match(/^OFXHEADER:100/);
                expect(content).to.include(`<TRNUID>deposit-${depositId}`);
                expect(content).to.include(`<ACCTID>deposit-${depositId}`);
                expect(content).to.include(`<FITID>deposit-${depositId}-1`);
                expect(content).to.include(`<FITID>deposit-${depositId}-2`);
                expect(content).to.include("<DTSTART>20240603");
                expect(content).to.include("<DTEND>20240603");
                expect(content).to.include(`<TRNAMT>${amount}`);
                expect(content).to.include(`<TRNAMT>${secondAmount}`);
                expect(content).to.include(`<BALAMT>${total}`);
                expect(content).to.include("<NAME>OFX structure &amp; escaping");
                expect(content).to.not.include("&amp;amp;");
                expect(content).to.not.include("</STMTTRNRS></BANKTRANLIST>");

                for (const tag of [
                    "<BANKTRANLIST>",
                    "</BANKTRANLIST>",
                    "<STMTRS>",
                    "</STMTRS>",
                    "<STMTTRNRS>",
                    "</STMTTRNRS>",
                    "<LEDGERBAL>",
                    "</LEDGERBAL>",
                ]) {
                    expect(content.split(tag), tag).to.have.length(2);
                }
                for (const tag of ["<STMTTRN>", "</STMTTRN>"]) {
                    expect(content.split(tag), tag).to.have.length(3);
                }

                let previous = -1;
                for (const tag of [
                    "<BANKACCTFROM>",
                    "</BANKACCTFROM>",
                    "<BANKTRANLIST>",
                    "<DTSTART>",
                    "<DTEND>",
                    "<STMTTRN>",
                    "</STMTTRN>",
                    "</BANKTRANLIST>",
                    "<LEDGERBAL>",
                    "<BALAMT>",
                    "<DTASOF>",
                    "</LEDGERBAL>",
                    "</STMTRS>",
                    "</STMTTRNRS>",
                    "</BANKMSGSRSV1>",
                    "</OFX>",
                ]) {
                    const index = content.indexOf(tag);
                    expect(index, tag).to.be.greaterThan(previous);
                    previous = index;
                }
            });
        });
    });
});
