/** Sorting, search and paging for the two status mismatch lists. */
$(() => {
  window.CRM?.onLocalesReady?.(() => {
    $("#familyMismatches, #personMismatches").each((_, table) => {
      $(table).DataTable({ autoWidth: false, ...window.CRM?.plugin?.peopleDataTable });
    });
  });
});
