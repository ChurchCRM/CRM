/// <reference types="cypress" />

describe("API - church register entries on people", () => {
    const lastName = `Registerqa${Date.now()}`;
    const BAPTISM = 1;
    const MARRIAGE = 4;
    const FUNERAL = 6;
    let familyId;
    let headId;
    let spouseId;

    const register = (personId) => cy.makePrivateAdminAPICall("GET", `/api/person/${personId}/register`, null, 200).its("body");
    const family = () => cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 200).its("body");

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: lastName },
            members: [
                { firstName: "Ruth", lastName, roleId: 1, gender: 2 },
                { firstName: "Boaz", lastName, roleId: 2, gender: 1 },
            ],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            headId = Number(body.find((p) => p.text.startsWith("Ruth")).objid);
            spouseId = Number(body.find((p) => p.text.startsWith("Boaz")).objid);
        });
    });

    after(() => {
        for (const personId of [headId, spouseId].filter(Boolean)) {
            register(personId).then(({ entries }) => {
                for (const entry of entries) {
                    cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}/register/${entry.id}`, null, [200, 404]);
                }
            });
        }
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("records a baptism with its officiant and register reference, then corrects it", () => {
        cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, {
            typeId: BAPTISM, date: "2019-04-21", officiantId: 1, witnesses: "Naomi <b>Smith</b>", place: "River chapel", volume: "3", page: "12", entryNumber: "45",
        }, 201).then(({ body }) => {
            expect(body.types.map((t) => t.name)).to.include.members(["Baptism", "Marriage", "Funeral"]);
            const entry = body.entries.find((e) => e.typeId === BAPTISM);
            expect(entry).to.include({ typeName: "Baptism", kind: "general", date: "2019-04-21", personId: headId, officiantId: 1, witnesses: "Naomi Smith", place: "River chapel", reference: "Vol. 3, p. 12, no. 45", asPartner: false });
            expect(entry.officiantName).to.not.be.empty;
            expect(body.notices).to.deep.equal([]);

            cy.makePrivateAdminAPICall("PUT", `/api/person/${headId}/register/${entry.id}`, { typeId: BAPTISM, date: "2019-04-28", officiantName: "Visiting pastor", remarks: "Received by immersion" }, 200).then(({ body: updated }) => {
                expect(updated.entries.find((e) => e.id === entry.id)).to.include({ date: "2019-04-28", officiantId: null, officiantName: "Visiting pastor", remarks: "Received by immersion", reference: "" });
            });
        });
        register(spouseId).its("entries").should("have.length", 0);
    });

    it("adds nothing when a create is resent, even after the entry was corrected", () => {
        const confirmation = { typeId: 2, date: "2019-05-05", place: "River chapel", createToken: `${lastName}-a` };
        const onDay = (entries) => entries.filter((e) => e.date === confirmation.date);
        cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, confirmation, 201).then(({ body }) => {
            const entry = onDay(body.entries)[0];
            cy.makePrivateAdminAPICall("PUT", `/api/person/${headId}/register/${entry.id}`, { ...confirmation, place: "Main sanctuary" }, 200);
        });
        cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, confirmation, 201).then(({ body }) => {
            expect(onDay(body.entries)).to.have.length(1);
            expect(onDay(body.entries)[0].place).to.eq("Main sanctuary");
            expect(body.notices[0].message).to.contain("already saved");
        });
        cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, { ...confirmation, place: "Main sanctuary", createToken: `${lastName}-b` }, 201).then(({ body }) => {
            expect(onDay(body.entries)).to.have.length(2);
        });
    });

    it("keeps a shortened name for a linked person whose full name does not fit, and refuses a typed one", () => {
        const longLast = lastName.padEnd(50, "x");
        cy.getSystemConfig("iPersonNameStyle").then((style) => {
            cy.setSystemConfig("iPersonNameStyle", "4");
            cy.makePrivateAdminAPICall("POST", "/api/families", {
                family: { name: longLast },
                members: [{ firstName: "F".repeat(50), middleName: "M".repeat(50), lastName: longLast, roleId: 1, gender: 1 }],
            }, 201).then(({ body }) => {
                const longFamilyId = body.family.id;
                cy.makePrivateAdminAPICall("GET", `/api/persons/search/${longLast}`, null, 200).then(({ body: found }) => {
                    const longId = Number(found.find((p) => p.text.startsWith("FFF")).objid);
                    cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, { typeId: MARRIAGE, date: "1998-01-01", partnerId: longId, officiantId: longId }, 201).then(({ body: saved }) => {
                        const entry = saved.entries.find((e) => e.date === "1998-01-01");
                        expect(entry).to.include({ partnerId: longId, officiantId: longId });
                        expect(entry.partnerName).to.have.length(150);
                        expect(entry.officiantName).to.have.length(150);
                        // The long-named family can only be removed once no entry links to it.
                        cy.makePrivateAdminAPICall("DELETE", `/api/person/${headId}/register/${entry.id}`, null, 200);
                    });
                    cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, { typeId: BAPTISM, date: "1998-01-01", officiantName: "x".repeat(151) }, 400)
                        .its("body.message").should("eq", "Officiant is longer than 150 characters.");
                });
                cy.then(() => cy.cleanupFamilies([longFamilyId]));
            });
            cy.restoreSystemConfig("iPersonNameStyle", style);
        });
    });

    it("refuses an entry with no type, a bad date or a marriage with no partner, and saves nothing", () => {
        const refused = (body, message) =>
            cy.makePrivateAdminAPICall("POST", `/api/person/${spouseId}/register`, body, 400).its("body.message").should("eq", message);
        refused({ typeId: 999, date: "2019-01-01" }, "Choose a register type.");
        refused({ typeId: BAPTISM, date: "2019-02-30" }, "Enter the date of the entry.");
        refused({ typeId: MARRIAGE, date: "2019-06-01" }, "Choose or name the marriage partner.");
        refused({ typeId: MARRIAGE, date: "2019-06-01", partnerId: spouseId }, "A marriage partner must be another person.");
        refused({ typeId: BAPTISM, date: "2019-01-01", place: "x".repeat(256) }, "Place is longer than 255 characters.");
        register(spouseId).its("entries").should("have.length", 0);
        cy.makePrivateAdminAPICall("PUT", `/api/person/${spouseId}/register/999999`, { typeId: BAPTISM, date: "2019-01-01" }, 404);
    });

    it("keeps a marriage as one entry on both records and fills only a blank family wedding date", () => {
        family().its("Weddingdate").should("be.null");
        cy.makePrivateAdminAPICall("POST", `/api/person/${headId}/register`, { typeId: MARRIAGE, date: "2019-06-15", partnerId: spouseId, place: "Main sanctuary" }, 201).then(({ body }) => {
            const marriage = body.entries.find((e) => e.typeId === MARRIAGE);
            expect(marriage).to.include({ kind: "marriage", partnerId: spouseId, asPartner: false });
            expect(marriage.partnerName).to.contain("Boaz");
            expect(body.notices).to.have.length(1);
            expect(body.notices[0].type).to.eq("success");
            family().its("Weddingdate").should("match", /^2019-06-15/);

            register(spouseId).then(({ entries }) => {
                expect(entries).to.have.length(1);
                expect(entries[0]).to.include({ id: marriage.id, asPartner: true, personId: headId });
            });

            cy.makePrivateAdminAPICall("PUT", `/api/person/${spouseId}/register/${marriage.id}`, { typeId: MARRIAGE, date: "2019-06-22", partnerId: spouseId, place: "Main sanctuary" }, 200).then(({ body: updated }) => {
                expect(updated.notices[0].type).to.eq("warning");
                expect(updated.entries[0]).to.include({ date: "2019-06-22", personId: headId, partnerId: spouseId });
            });
            family().its("Weddingdate").should("match", /^2019-06-15/);
        });
    });

    it("records a marriage to someone outside ChurchCRM by name and leaves the family alone", () => {
        cy.makePrivateAdminAPICall("POST", `/api/person/${spouseId}/register`, { typeId: MARRIAGE, date: "2001-05-05", partnerName: "Orpah Moab" }, 201).then(({ body }) => {
            expect(body.entries.find((e) => e.partnerName === "Orpah Moab")).to.include({ partnerId: null, asPartner: false });
            expect(body.notices[0].type).to.eq("info");
        });
        family().its("Weddingdate").should("match", /^2019-06-15/);
    });

    it("warns that a funeral entry does not record the date of death", () => {
        cy.makePrivateAdminAPICall("POST", `/api/person/${spouseId}/register`, { typeId: FUNERAL, date: "2020-01-10" }, 201).then(({ body }) => {
            expect(body.notices[0].type).to.eq("warning");
            expect(body.notices[0].message).to.contain("No date of death is recorded");
        });
        cy.makePrivateAdminAPICall("GET", `/api/person/${spouseId}`, null, 200).its("body.DateDeceased").should("not.exist");
    });

    it("blocks deleting a person who is in the register until the entries are removed", () => {
        cy.makePrivateAdminAPICall("DELETE", `/api/person/${spouseId}`, null, [400, 403, 409]).its("body.message").should("contain", "church register entries");
        register(spouseId).then(({ entries }) => {
            const marriage = entries.find((e) => e.asPartner);
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${spouseId}/register/${marriage.id}`, null, 200).its("body.entries").should("have.length", entries.length - 1);
        });
        family().its("Weddingdate").should("match", /^2019-06-15/);
    });

    it("lets staff without the register permissions read a person's entries but not change them", () => {
        cy.makePrivatePlainAuthAPICall("GET", `/api/person/${headId}/register`, null, 200);
        cy.makePrivatePlainAuthAPICall("POST", `/api/person/${headId}/register`, { typeId: BAPTISM, date: "2019-04-21" }, 403);
        cy.makePrivatePlainAuthAPICall("PUT", `/api/person/${headId}/register/1`, { typeId: BAPTISM, date: "2019-04-21" }, 403);
        cy.makePrivatePlainAuthAPICall("DELETE", `/api/person/${headId}/register/1`, null, 403);
    });
});
