/// <reference types="cypress" />

import { saveFamilyEditor } from "../../../support/family-editor";
import { visitPeopleImport } from "../../../support/people-import";
import { createPersonInEditor } from "../../../support/person-editor";

describe("Telegram, MAX and VKontakte contact fields (#14750)", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const surname = `Messenger${suffix}`;
    const invite = `https://max.ru/u/${"f9LHodD0cOLZ".repeat(8)}`;
    const people = [];
    const families = [];
    let propertyId;

    const familyOf = (personId) =>
        cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body }) => {
            families.push(Number(body.FamId));
            return Number(body.FamId);
        });
    const addPerson = (firstName, family, fields) =>
        createPersonInEditor({ FirstName: firstName, LastName: surname, Gender: 1, Classification: 1, Family: family, FamilyRole: 1, ...fields }).then((id) => {
            people.push(id);
            return id;
        });
    const uploadPeople = (header, row) => {
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        visitPeopleImport();
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(`${header}\n${row}`), fileName: "people.csv", mimeType: "text/csv" },
            { force: true },
        );
        cy.get("#csv-import-form button[type=submit]").click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
    };
    const mappedTo = (header) => cy.get(`#mapping-tbody select[data-header="${header}"]`).invoke("val");

    after(() => {
        if (propertyId) {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/properties/definition/${propertyId}`, null, [200, 404]);
        }
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            body.forEach(({ objid }) => {
                people.push(objid);
                familyOf(objid);
            });
        });
        cy.then(() => {
            cy.cleanupFamilies([...new Set(families.filter((id) => id > 0))]);
            cy.cleanupPeople([...new Set(people)]);
        });
    });

    it("saves, shows and clears a person's messenger fields, including a long MAX invite link", () => {
        cy.setupAdminSession();
        cy.visit("/people/person/2/edit");
        cy.get("#Telegram").clear().type("ivan_p");
        cy.get("#Max").clear().invoke("val", invite);
        cy.get("#VK").clear().type("id12345");
        cy.get('button[name="PersonSubmit"]').click();
        cy.url().should("include", "/people/view/2");
        cy.get("#person-telegram").should("have.attr", "href", "https://t.me/ivan_p").and("contain.text", "ivan_p");
        cy.get("#person-max").should("have.attr", "href", invite).and("contain.text", "MAX").and("not.contain.text", "max.ru");
        cy.get("#person-vk").should("have.attr", "href", "https://vk.com/id12345");

        cy.visit("/people/person/2/edit");
        cy.get("#Telegram").should("have.value", "ivan_p").clear();
        cy.get("#Max").should("have.value", invite).clear();
        cy.get("#VK").clear();
        cy.get('button[name="PersonSubmit"]').click();
        cy.url().should("include", "/people/view/2");
        cy.get("#person-telegram, #person-max, #person-vk").should("not.exist");
    });

    it("saves, shows and clears a family's messenger fields", () => {
        cy.setupAdminSession();
        cy.visit("/people/family/1/edit");
        cy.get("#Facebook").clear().type("campbell.family");
        cy.get("#Telegram").clear().type("campbells");
        cy.get("#Max").clear().type("campbells_max");
        cy.get("#VK").clear().type("campbells_vk");
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-facebook").should("have.attr", "href", "https://www.facebook.com/campbell.family");
        cy.get("#family-telegram").should("have.attr", "href", "https://t.me/campbells");
        cy.get("#family-max").should("have.attr", "href", "https://max.ru/campbells_max");
        cy.get("#family-vk").should("have.attr", "href", "https://vk.com/campbells_vk");

        cy.visit("/people/family/1/edit");
        ["#Facebook", "#Telegram", "#Max", "#VK"].forEach((field) => cy.get(field).clear());
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname").should("match", /\/people\/family\/1$/);
        cy.get("#family-facebook, #family-telegram, #family-max, #family-vk").should("not.exist");
    });

    it("previews merges that differ in VKontakte and exports the household's own contacts", () => {
        addPerson("Anna", -1, { VK: "anna_vk", Telegram: "anna_tg" }).then((anna) => {
            familyOf(anna).then((home) => {
                addPerson("Boris", home, { VK: "boris_vk", Telegram: "boris_tg" }).then((boris) => {
                    cy.makePrivateAdminAPICall("GET", `/admin/api/person-merge/preview?winner=${anna}&duplicate=${boris}`, null, 200)
                        .its("body.conflicts")
                        .should((rows) => expect(rows.map(({ key }) => key)).to.include("person:Vk"));
                });
                saveFamilyEditor(home, { VK: "home_vk", Telegram: "home_tg" });
                addPerson("Vera", -1, {}).then((vera) => {
                    familyOf(vera).then((other) => {
                        saveFamilyEditor(other, { VK: "other_vk" });
                        cy.makePrivateAdminAPICall("GET", `/admin/api/family-merge/preview?winner=${home}&duplicate=${other}`, null, 200)
                            .its("body.conflicts")
                            .should((rows) => expect(rows.map(({ key }) => key)).to.include("family:Vk"));
                    });
                });
            });
        });

        const exported = (Format) =>
            cy.request({ method: "POST", url: "/admin/export/csv", form: true, body: { Format, Source: "filters", FirstName: 1, Telegram: 1, VK: 1 } })
                .its("body");
        exported("Rollup").should("contain", "home_tg").and("contain", "home_vk").and("not.contain", "anna_").and("not.contain", "boris_");
        exported("Default").should("contain", "anna_tg").and("contain", "boris_vk").and("not.contain", "home_");
        cy.request({ method: "POST", url: "/admin/export/csv", form: true, body: { Format: "Default", Source: "filters", FirstName: 1, FamilyTelegram: 1, FamilyVK: 1 } })
            .its("body")
            .should("contain", "Family Telegram")
            .and("match", /"?Anna"?.*home_tg.*home_vk/)
            .and("not.contain", "anna_tg");
    });

    it("offers a duplicate's VKontakte name as a value the kept person gains", () => {
        addPerson("Kira", -1, {}).then((kept) => {
            familyOf(kept).then((home) => {
                addPerson("Kira", home, { VK: "kira_vk" }).then((duplicate) => {
                    cy.makePrivateAdminAPICall("GET", `/admin/api/person-merge/preview?winner=${kept}&duplicate=${duplicate}`, null, 200)
                        .its("body.fills")
                        .should("deep.include", { label: "VKontakte", value: "kira_vk" });
                });
            });
        });
    });

    it("imports a household's own messenger columns once and reports a different value on a later row", () => {
        cy.adminRequestLogin();
        uploadPeople(
            "FamilyID,FirstName,LastName,Family Facebook,Family Telegram,Family MAX,Family VKontakte",
            `1,Oleg,${surname},oleg.home,@home_one,${invite},home_vk1\n1,Olga,${surname},oleg.home,home_two,${invite},home_vk1`,
        );
        mappedTo("Family Facebook").should("eq", "FamilyFacebook");
        mappedTo("Family Telegram").should("eq", "FamilyTelegram");
        mappedTo("Family MAX").should("eq", "FamilyMax");
        mappedTo("Family VKontakte").should("eq", "FamilyVK");
        cy.get("#execute-import").click();
        cy.get("#summary-imported", { timeout: 20000 }).should("have.text", "2");
        cy.get("#summary-check-import").click();
        cy.get("#importBatches").should("contain.text", "home_two").and("not.contain.text", "oleg.home");
        cy.request(`/api/persons/search/${surname}`).its("body").then((found) => {
            const { objid } = found.find(({ text }) => text.startsWith("Oleg "));
            familyOf(objid).then((home) => {
                cy.visit(`/people/family/${home}`);
                cy.get("#family-facebook").should("have.attr", "href", "https://www.facebook.com/oleg.home");
                cy.get("#family-telegram").should("have.attr", "href", "https://t.me/home_one");
                cy.get("#family-max").should("have.attr", "href", invite);
                cy.get("#family-vk").should("have.attr", "href", "https://vk.com/home_vk1");
            });
        });
    });

    it("imports messenger columns and reports a value that is too long", () => {
        cy.adminRequestLogin();
        uploadPeople("FirstName,LastName,Telegram,MAX,VK", `Gleb,${surname},@gleb_tg,${invite},${"x".repeat(256)}`);
        mappedTo("Telegram").should("eq", "Telegram");
        mappedTo("MAX").should("eq", "Max");
        mappedTo("VK").should("eq", "VK");
        cy.get("#execute-import").click();
        cy.get("#summary-imported", { timeout: 20000 }).should("have.text", "1");
        cy.get("#summary-check-import").click();
        cy.get("#importBatches").should("contain.text", "Too long, so it was not imported");
        cy.request(`/api/persons/search/${surname}`).its("body").then((found) => {
            const { objid } = found.find(({ text }) => text.startsWith("Gleb "));
            cy.visit(`/people/view/${objid}`);
            cy.get("#person-telegram").should("have.attr", "href", "https://t.me/gleb_tg");
            cy.get("#person-max").should("have.attr", "href", invite);
            cy.get("#person-vk").should("not.exist");
        });
    });

    it("keeps mapping a bare header to the church's own property of that name", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/properties/definitions", { class: "p", propertyTypeId: 1, names: "Telegram" }, 200);
        cy.adminRequestLogin();
        uploadPeople("FirstName,LastName,Telegram,VK", `Dina,${surname},dina_tg,dina_vk`);
        mappedTo("VK").should("eq", "VK");
        mappedTo("Telegram").should("match", /^pprop_\d+$/).then((value) => {
            propertyId = value.replace("pprop_", "");
        });
    });
});
