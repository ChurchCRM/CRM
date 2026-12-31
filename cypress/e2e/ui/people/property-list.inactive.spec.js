const personProperty = "Workshop availability";
const familyProperty = "Household delivery instructions";
const values = ["Tuesday evening", "Thursday morning"];
const holders = [2, 3];
const familyId = 1;
const configName = "iDoNotEmailPropertyId";
let personPropertyId;
let familyPropertyId;
let originalEmailProperty;

function createProperty(kind, typeId, name) {
    const url = `/admin/properties/${kind}/new`;
    return cy.request(url).then(({ body }) => {
        const token = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("input[name=csrf_token]").first().val();
        cy.request({
            method: "POST",
            url,
            form: true,
            followRedirect: false,
            body: { csrf_token: token, propertyTypeId: typeId, name, prompt: "Details" },
        }).its("status").should("eq", 302);
        return cy.request(`/api/people/properties/${kind}`).its("body").then((properties) => {
            const property = properties.find(({ ProName }) => ProName === name);
            expect(property, name).to.exist;
            return property.ProId;
        });
    });
}

function setStatus(kind, name, active) {
    cy.visit(`/people/properties/${kind}`);
    cy.contains("tr", name).within(() => {
        cy.get('button[data-bs-toggle="dropdown"]').click();
        cy.contains('button[name="active"]', active ? "Set Active" : "Set Inactive").click();
    });
    cy.contains("tr", name).find("td").eq(3).should("contain.text", active ? "Active" : "Inactive");
}

function assignedValue(kind, recordId, propertyId, value) {
    cy.request(`/api/people/properties/${kind}/${recordId}`).its("body").should((assignments) => {
        expect(assignments.find(({ id }) => id === propertyId)).to.include({ value });
    });
}

function assertPeopleExport(includesProperty) {
    cy.window().should((win) => {
        const table = win.$("#members").DataTable();
        const { exportOptions } = win.CRM.plugin.peopleDataTable.buttons[0];
        const { header, body } = table.buttons.exportData(exportOptions);
        const propertiesColumn = header.indexOf("Properties");
        expect(propertiesColumn).to.be.greaterThan(-1);
        expect(body).to.have.length(2);
        for (const row of body) {
            if (includesProperty) {
                expect(row[propertiesColumn]).to.include(personProperty);
            } else {
                expect(row[propertiesColumn]).not.to.include(personProperty);
            }
        }
    });
}

describe("An admin retires properties while staff can clean up existing assignments", () => {
    before(() => {
        cy.setupAdminSession();
        createProperty("person", 1, personProperty).then((id) => {
            personPropertyId = id;
            holders.forEach((personId, index) => {
                cy.request("POST", `/api/people/properties/person/${personId}/${id}`, { value: values[index] });
            });
        });
        createProperty("family", 2, familyProperty).then((id) => {
            familyPropertyId = id;
            cy.request("POST", `/api/people/properties/family/${familyId}/${id}`, { value: "Use the side door" });
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.restoreSystemConfig(configName, originalEmailProperty);
        cy.then(() => {
            [personPropertyId, familyPropertyId].filter(Boolean).forEach((id) => {
                cy.makePrivateAdminAPICall("DELETE", `/admin/api/properties/definition/${id}`, null, 200);
            });
        });
    });

    it("keeps both people and their values accessible while hiding the property from assignment and output", () => {
        const report = "/people/reports/person-by-property";
        const propertyOption = () => `#property option[value="${personPropertyId}"]`;
        cy.visit(report);
        cy.get(propertyOption()).should("have.text", personProperty);
        cy.visit("/people/properties/p");
        cy.contains("tr", personProperty).find(".property-count-link").should("have.text", "2").click();
        assertPeopleExport(true);

        setStatus("p", personProperty, false);
        cy.contains("tr", personProperty).find(".property-count-link").should("have.text", "2").click();
        cy.get("#person-property-filter").should("contain", `${personProperty} (Inactive)`);
        assertPeopleExport(false);
        cy.visit("/people/list?personActiveStatus=all&familyActiveStatus=all");
        cy.get(".filter-Properties").should(($select) => {
            expect($select[0].tomselect.options[personPropertyId].text).to.eq(`${personProperty} (Inactive)`);
        }).then(($select) => $select[0].tomselect.addItem(String(personPropertyId)));
        cy.get("#members tbody tr").should("have.length", 2);

        holders.forEach((id, index) => {
            cy.visit(`/people/view/${id}`);
            cy.contains(".list-group-item", personProperty).should("contain", "Inactive").and("contain", values[index])
                .find(".remove-property-btn").should("be.visible");
            assignedValue("person", id, personPropertyId, values[index]);
        });
        cy.visit("/people/view/4");
        cy.get("#add-person-property-btn").click();
        cy.get(`#input-person-properties option[value="${personPropertyId}"]`).should("not.exist");
        cy.request({
            method: "POST",
            url: `/api/people/properties/person/4/${personPropertyId}`,
            body: { value: "Stale form" },
            failOnStatusCode: false,
        }).its("status").should("eq", 409);

        cy.visit(`${report}?property=${personPropertyId}`);
        cy.get(propertyOption()).should("not.exist");
        cy.get('#reportResults tbody tr[data-person-id]').should("not.exist");
        cy.request(`${report}/csv?property=${personPropertyId}`).its("body")
            .should("not.include", values[0]).and("not.include", values[1]);

        setStatus("p", personProperty, true);
        cy.visit("/people/view/4");
        cy.get("#add-person-property-btn").click();
        cy.get(`#input-person-properties option[value="${personPropertyId}"]`).should("have.text", personProperty);
        cy.visit(`${report}?property=${personPropertyId}`);
        cy.get(propertyOption()).should("have.text", personProperty);
        cy.get("#reportResults tbody").should("contain", values[0]).and("contain", values[1]);
        holders.forEach((id, index) => assignedValue("person", id, personPropertyId, values[index]));
    });

    it("lets staff remove an inactive assignment from a family profile", () => {
        setStatus("f", familyProperty, false);
        cy.contains("tr", familyProperty).find(".property-count-link").should("have.text", "1").click();
        cy.get("#family-property-filter").should("contain", `${familyProperty} (Inactive)`);
        cy.visit("/people/family/wizard");
        cy.get(".wizard-property-check").should("have.length.greaterThan", 0);
        cy.get(`.wizard-property-check[value="${familyPropertyId}"]`).should("not.exist");
        cy.visit(`/people/family/${familyId}`);
        cy.contains("#family-properties .list-group-item", familyProperty)
            .should("contain", "Inactive").and("contain", "Use the side door")
            .find(".remove-family-property-btn").click();
        cy.get(".modal.show .btn-danger").click();
        cy.contains("#family-properties .list-group-item", familyProperty).should("not.exist");
        cy.request(`/api/people/properties/family/${familyId}`).its("body").should((assignments) => {
            expect(assignments.map(({ id }) => id)).not.to.include(familyPropertyId);
        });
    });

    it("protects the Do Not Email property from disabling and both deletion paths", () => {
        cy.getSystemConfig(configName).then((value) => {
            originalEmailProperty = value;
        });
        cy.setSystemConfig(configName, personPropertyId);
        cy.setupAdminSession();
        cy.visit("/people/properties/p");
        cy.contains("tr", personProperty).within(() => {
            cy.contains("In Use");
            cy.get('button[data-bs-toggle="dropdown"]').click();
            cy.get('button[name="active"], .delete-property-btn').should("not.exist");
        });
        cy.get('input[name="csrf_token"]').first().invoke("val").then((token) => {
            cy.request({
                method: "POST",
                url: `/people/properties/${personPropertyId}/status`,
                form: true,
                body: { csrf_token: token, active: "0" },
                failOnStatusCode: false,
            }).its("status").should("eq", 409);
            cy.request({
                method: "DELETE",
                url: `/admin/api/properties/definition/${personPropertyId}`,
                headers: { "X-CSRF-Token": token },
                failOnStatusCode: false,
            }).its("status").should("eq", 409);
            cy.request({
                method: "DELETE",
                url: "/people/properties/types/1",
                headers: { "X-CSRF-Token": token },
                failOnStatusCode: false,
            }).its("status").should("eq", 409);
        });
        assignedValue("person", holders[0], personPropertyId, values[0]);
    });
});
