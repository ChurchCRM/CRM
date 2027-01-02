export const giftReviewUrl = (familyId, year) => `/finance/reports/giving-statements/gifts/${familyId}/${year}`;

export const postGiftReview = (url, html, action, fields = {}, options = {}) => {
    const page = Cypress.$("<div>").html(html);
    return cy.request({
        method: "POST", url, form: true,
        body: {
            csrf_token: page.find('[name="csrf_token"]').first().val(),
            giftToken: page.find('[name="giftToken"]').val(),
            giftAction: action,
            ...fields,
        },
        ...options,
    });
};

export const confirmSeparateZeroGifts = (familyId, year) => {
    const url = giftReviewUrl(familyId, year);
    return cy.request({ url, failOnStatusCode: false }).then(({ body }) => {
        const page = Cypress.$("<div>").html(body);
        if (page.find('[value="separate-zero"]').length && !page.find("[data-gift-totals]").length) {
            return postGiftReview(url, body, "separate-zero");
        }
    });
};
