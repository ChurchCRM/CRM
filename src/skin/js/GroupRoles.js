function UpdateRoles() {
  var group_ID = $("#GroupID option:selected").val(); // get the selected group ID
  window.CRM.groups.getRoles(group_ID, { suppressErrorDialog: true }).done((data) => {
    // i18next-disable-next-line
    var html = '<option value="">' + i18next.t("All Roles") + "</option>";
    $.each(data, (index, value) => {
      html += '<option value="' + value.OptionId + '"';
      // i18next-disable-next-line
      html += ">" + window.CRM.escapeHtml(i18next.t(value.OptionName)) + "</option>";
    });
    $("#GroupRole").html(html);
  });
}

$(document).ready((e, confirmed) => {
  $("#GroupID").on("change", UpdateRoles);
  $("#addToGroup").click(() => {
    window.CRM.groups.addGroup((data) => {
      $("#GroupID").append(new Option(data.Name, data.Id, true, true));
      $("#GroupRole")
        .empty()
        .append(new Option("", "", true, true));
      document.forms.CartToGroup.submit();
    });
  });
});
