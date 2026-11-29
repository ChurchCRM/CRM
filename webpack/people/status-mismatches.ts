/** /people/status-mismatches: sorting, search and paging for the two server-rendered lists. */
$(() => {
  window.CRM?.onLocalesReady?.(() => {
    $("#familyMismatches, #personMismatches").each((_, table) => {
      $(table).DataTable({ autoWidth: false, ...window.CRM?.plugin?.dataTable });
    });
  });
});
