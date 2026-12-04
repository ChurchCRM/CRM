export function checkImportLayout(...selectors) {
    for (const width of [1440, 820, 390]) {
        cy.viewport(width, 900);
        for (const theme of ["light", "dark"]) {
            cy.get("html").invoke("attr", "data-bs-theme", theme);
            for (const selector of selectors) {
                cy.get(selector).should("be.visible").and(($element) => {
                    const { left, right } = $element[0].getBoundingClientRect();
                    expect(left, `${theme} ${width}px ${selector} left edge`).to.be.at.least(-1);
                    expect(right, `${theme} ${width}px ${selector} right edge`).to.be.at.most(width + 1);
                });
            }
        }
    }
    cy.viewport(1000, 660);
    cy.get("html").invoke("attr", "data-bs-theme", "light");
}
