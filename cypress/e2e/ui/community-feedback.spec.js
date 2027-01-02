/// <reference types="cypress" />

describe("Community Feedback", () => {
    beforeEach(() => cy.setupAdminSession());

    it("asks for a vote and links the church registration form", () => {
        cy.visit("/system/community-feedback");
        cy.contains("Open an idea. Vote with");
        cy.contains("What we are building comes first.");
        cy.contains("What this page is for").should("not.exist");
        cy.get('a[href="https://forms.gle/F1xgoBaWUD1Fy7Bn9"]').should("be.visible");
    });

    it("shows an icon in the top nav and a link in the Support menu", () => {
        cy.visit("/system/community-feedback");
        cy.contains("Help shape ChurchCRM").should("not.exist");
        cy.get('a[title="Review what we are considering"]').should("be.visible");
        cy.get("#supportMenu").click();
        cy.get("#supportMenu")
            .parent()
            .find('a[href*="/system/community-feedback"]')
            .should("be.visible");
    });

    it("loads topics from the feedback endpoint", () => {
        cy.intercept("GET", "**/api/community-feedback", {
            statusCode: 200,
            body: {
                count: 1,
                items: [
                    {
                        id: "sample",
                        title: "Sample topic",
                        summary: "A short summary",
                        category: "Feature Proposal",
                        discussionUrl: "https://github.com/ChurchCRM/CRM/discussions/1",
                        expiresAt: null,
                    },
                ],
            },
        }).as("feedback");
        cy.visit("/system/community-feedback");
        cy.wait("@feedback");
        cy.get("#communityFeedbackCount").should("contain", "1");
        cy.contains("Sample topic");
        cy.get("#communityFeedbackHeader").should("be.visible");
        cy.get("#communityFeedbackVotingCount").should("have.text", "1");
        cy.get("#communityFeedbackSelectedStat").should("not.be.visible");
        cy.get("#communityFeedbackList .community-feedback-section").should("have.length", 1);
        cy.get("#communityFeedbackList .community-feedback-count").should("have.text", "1");
        cy.get("#communityFeedbackList").contains("Show all").should("not.exist");
        cy.get(".col-lg-4").contains("How to respond");
    });

    it("opens both groups under a header that counts each one", () => {
        cy.intercept("GET", "**/api/community-feedback", {
            statusCode: 200,
            body: {
                count: 4,
                items: [
                    {
                        id: "voting-sample",
                        title: "Voting topic",
                        summary: "Still open for votes",
                        category: "Feature Proposal",
                        discussionUrl: "https://github.com/ChurchCRM/CRM/discussions/1",
                        expiresAt: null,
                    },
                    {
                        id: "voting-more",
                        title: "Another voting topic",
                        summary: "Also open",
                        category: "Feature Proposal",
                        discussionUrl: "https://github.com/ChurchCRM/CRM/discussions/2",
                        expiresAt: null,
                    },
                    {
                        id: "selected-sample",
                        title: "Selected topic",
                        summary: "This one is locked and being built",
                        stage: "selected",
                        trackingUrl: "https://github.com/ChurchCRM/CRM/issues/12367",
                        statusNote: "Being built now",
                        expiresAt: null,
                    },
                    {
                        id: "selected-more",
                        title: "Another selected topic",
                        summary: "Also being built",
                        stage: "selected",
                        trackingUrl: "https://github.com/ChurchCRM/CRM/issues/12368",
                        statusNote: "Being built now",
                        expiresAt: null,
                    },
                ],
            },
        }).as("feedback");
        cy.visit("/system/community-feedback");
        cy.wait("@feedback");
        cy.get("#communityFeedbackList .community-feedback-section")
            .should("have.length", 2)
            .eq(0)
            .should("have.attr", "data-stage", "selected");
        cy.get("#communityFeedbackSelectedCount").should("have.text", "2");
        cy.get("#communityFeedbackVotingCount").should("have.text", "2");
        cy.get('[data-stage="selected"] .community-feedback-count').should("have.text", "2");
        cy.get('[data-stage="voting"] .community-feedback-count').should("have.text", "2");
        cy.contains("Selected topic").should("be.visible");
        cy.contains("Another selected topic").should("be.visible");
        cy.contains("Voting topic").should("be.visible");
        cy.contains("Another voting topic").should("be.visible");
        cy.get("#communityFeedbackList").contains("Show all").should("not.exist");
        cy.get('[data-stage="selected"]').within(() => {
            cy.contains("Being built now");
            cy.get('a[href="https://github.com/ChurchCRM/CRM/issues/12367"]').should("contain", "See the work");
            cy.contains("Review and vote").should("not.exist");
        });
        cy.get('[data-stage="voting"]').within(() => {
            cy.get('a[href="https://github.com/ChurchCRM/CRM/discussions/1"]').should("contain", "Review and vote");
        });
    });
});
