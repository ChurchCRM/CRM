// Timeline notes ChurchCRM writes itself read in each reader's language, whatever
// language the person who triggered them used. Notes people write stay as written.
describe("System timeline note language", () => {
    const surname = `SystemNote${Date.now()}`;
    const groupName = `Chorale ${surname}`;
    const memberNote = "<p>Rencontrée au culte</p>";
    const lena = 100;
    const lenaFamily = 20;
    let familyId;
    let personId;
    let groupId;

    const setAdminLanguage = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);
    const notesOfType = (id, type) =>
        cy
            .makePrivateAdminAPICall("GET", `/api/timeline/person/${id}`, null, 200)
            .its("body.timeline")
            .then((timeline) => timeline.filter((item) => item.type === type).map(({ text }) => text));
    const memberLanguage = (language) =>
        cy.request("/portal/profile/edit").then(({ body }) => {
            const token = body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];
            cy.request({ method: "POST", url: "/api/portal/me", body: { language }, headers: { "content-type": "application/json", "X-CSRF-Token": token } })
                .its("body.updated")
                .should("deep.eq", ["language"]);
        });

    before(() => {
        setAdminLanguage("fr_FR");
        cy.freshAdminFormLogin({ timeout: 10000 });
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName }, 200).then(({ body }) => {
            groupId = body.Id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/families", { family: { name: surname }, members: [{ firstName: "Camille", lastName: surname, roleId: 1, gender: 2 }] }, 201).then(
            ({ body }) => {
                familyId = body.family.id;
            },
        );
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            personId = body[0].objid;
            cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${personId}`, {}, 200);
            cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/note`, { text: memberNote, private: false }, 201);
            cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/note`, { text: "<p>Brouillon</p>", private: false }, 201).then(({ body: created }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/note/${created.note.id}`, null, 200);
            });
        });
    });

    after(() => {
        setAdminLanguage("");
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
    });

    it("stores notes written by a French administrator once and shows them in English and in French", () => {
        cy.freshAdminFormLogin({ timeout: 10000 });
        setAdminLanguage("");
        notesOfType(personId, "create").should("deep.eq", ["Created"]);
        notesOfType(personId, "group").should("deep.eq", [`Added to group: ${groupName}`]);
        notesOfType(personId, "delete-note").should("deep.eq", ["Note by Church Admin deleted"]);
        notesOfType(personId, "note").should("deep.eq", [memberNote]);

        setAdminLanguage("fr_FR");
        notesOfType(personId, "create").should("deep.eq", ["Créé"]);
        notesOfType(personId, "group").should("deep.eq", [`Rajouté au groupe: ${groupName}`]);
        notesOfType(personId, "delete-note").should("deep.eq", ["Note de Church Admin supprimée"]);
        notesOfType(personId, "note").should("deep.eq", [memberNote]);
    });

    it("translates the fields a French member changed in the Member Portal for each reader", () => {
        cy.signInAsMember(lena);
        memberLanguage("fr_FR");
        memberLanguage("");

        cy.freshAdminFormLogin({ timeout: 10000 });
        setAdminLanguage("");
        notesOfType(lena, "edit").its(0).should("eq", "Edited via the Member Portal: Language");
        setAdminLanguage("fr_FR");
        notesOfType(lena, "edit").its(0).should("eq", "Modifié via le Portail des fidèles : Langue");
    });

    it("shows a member's change request in their own words, even when it matches a field name", () => {
        cy.signInAsMember(lena);
        cy.request("/portal/profile/edit").then(({ body }) => {
            const token = body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];
            cy.request({
                method: "POST",
                url: "/api/portal/family/confirm",
                body: { result: "change-needed", comment: "Address" },
                headers: { "content-type": "application/json", "X-CSRF-Token": token },
            })
                .its("status")
                .should("eq", 200);
        });

        cy.freshAdminFormLogin({ timeout: 10000 });
        setAdminLanguage("fr_FR");
        cy.makePrivateAdminAPICall("GET", "/api/families/self-verify", null, 200)
            .its("body.families")
            .then((rows) => rows.find((row) => row.FamId === lenaFamily))
            .its("Text")
            .should("eq", "Address");
    });
});
