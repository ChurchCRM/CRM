/// <reference types="cypress" />

describe('API Private Admin Import CSV Families', () => {
  it('GET /admin/api/import/csv/families returns CSV attachment for admins', () => {
    cy.makePrivateAdminAPICall('GET', '/admin/api/import/csv/families', null, 200).then((resp) => {
      // Assert headers
      expect(resp.headers['content-type']).to.match(/text\/?csv/);
      expect(resp.headers['content-disposition']).to.match(/attachment;\s*filename=\"?csv-families-template.csv\"?/);

      // Header row only: no example people that could be imported by accident (#13431)
      const body = resp.body;
      expect(body).to.be.a('string');
      const rows = body.split('\n').filter((line) => line.trim() !== '');
      expect(rows).to.have.length(1);
      const headers = rows[0].split(',');
      ['FamilyID', 'FirstName', 'LastName', 'Classification', 'FamilyRole'].forEach((column) => {
        expect(headers, column).to.include(column);
      });
      expect(body).not.to.include('Smith');
    });
  });
});
