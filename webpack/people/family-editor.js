window.CRM.onLocalesReady(() => {
  const config = window.CRM.familyEditor;
  const escapeHtml = window.CRM.escapeHtml;

  window.DropdownManager.initializeCountryState("Country", "State", {
    userSelected: $("#Country").data("user-selected"),
    systemDefault: $("#Country").data("system-default"),
    stateOptionDivId: "stateOptionDiv",
    stateInputDivId: "stateInputDiv",
    stateTextboxId: "StateTextbox",
  });

  $(document).on("change", "#State", () => {
    $("#stateType").val($("#State").find("option").length > 1 ? "dropDown" : "input");
  });

  // The second country select has no blank option, so it falls back to the installation
  // default; the server stores no second address when no street line or city was entered.
  window.DropdownManager.initializeCountryState("SecondCountry", "SecondState", {
    userSelected: $("#SecondCountry").data("user-selected"),
    systemDefault: $("#SecondCountry").data("system-default"),
    stateOptionDivId: "secondStateOptionDiv",
    stateInputDivId: "secondStateInputDiv",
    stateTextboxId: "SecondStateTextbox",
  });

  $(document).on("change", "#SecondState", () => {
    $("#secondStateType").val($("#SecondState").find("option").length > 1 ? "dropDown" : "input");
  });

  // Convenience only: the server enforces the same rule.
  const syncSecondIsMailingState = () => {
    const hasSecondAddress = $("#SecondAddress1").val().trim().length > 0 || $("#SecondCity").val().trim().length > 0;
    const $flag = $("#SecondIsMailing");
    $flag.prop("disabled", !hasSecondAddress);
    if (!hasSecondAddress) {
      $flag.prop("checked", false);
    }
  };
  if ($("#SecondIsMailing").length > 0) {
    $(document).on("input change", "#SecondAddress1, #SecondCity", syncSecondIsMailingState);
    syncSecondIsMailingState();
  }

  // Phone fields with "No format" checked keep the number as typed, so the toggles go before the masks.
  window.CRM.formUtils.initializeAllPhoneMaskToggles();
  $("[data-mask]").inputmask();

  if (!config.canAddMembers) {
    return;
  }

  const options = (items, blank = '<option value="0">-</option>') =>
    blank + items.map((item) => `<option value="${Number(item.id)}">${escapeHtml(item.name)}</option>`).join("");
  const padded = (n) => (n < 10 ? `0${n}` : `${n}`);
  const roleOptions = options(config.familyRoles);
  const classOptions = options(
    config.classifications,
    '<option value="0">-</option><option value="" disabled>-----------------------</option>',
  );
  const gradeOptions = options(config.grades, '<option value="">-</option>');
  let monthOptions = '<option value="0">-</option>';
  config.labels.months.forEach((name, i) => {
    monthOptions += `<option value="${padded(i + 1)}">${escapeHtml(name)}</option>`;
  });
  let dayOptions = '<option value="0">-</option>';
  for (let d = 1; d <= 31; d++) {
    dayOptions += `<option value="${padded(d)}">${d}</option>`;
  }

  let rowCount = config.memberCount;
  $("#addFamilyMemberRow").on("click", () => {
    rowCount++;
    $("#familyMembersTbody").append(`
      <tr>
        <td>
          <input type="hidden" name="PersonID${rowCount}" value="">
          <input name="FirstName${rowCount}" type="text" value="" class="form-control form-control-sm">
        </td>
        <td><input name="MiddleName${rowCount}" type="text" value="" class="form-control form-control-sm"></td>
        <td><input name="LastName${rowCount}" type="text" value="" class="form-control form-control-sm"></td>
        <td><input name="Suffix${rowCount}" type="text" value="" class="form-control form-control-sm family-suffix-input"></td>
        <td>
          <select name="Gender${rowCount}" class="form-select form-select-sm">
            <option value="0">-</option>
            <option value="1">${escapeHtml(config.labels.male)}</option>
            <option value="2">${escapeHtml(config.labels.female)}</option>
          </select>
        </td>
        <td><select name="Role${rowCount}" class="form-select form-select-sm">${roleOptions}</select></td>
        <td><select name="BirthMonth${rowCount}" class="form-select form-select-sm">${monthOptions}</select></td>
        <td><select name="BirthDay${rowCount}" class="form-select form-select-sm">${dayOptions}</select></td>
        <td><input name="BirthYear${rowCount}" type="text" value="" class="form-control form-control-sm family-birth-year-input" maxlength="4"></td>
        <td><select name="Classification${rowCount}" class="form-select form-select-sm">${classOptions}</select></td>
        <td><select name="Grade${rowCount}" class="form-select form-select-sm">${gradeOptions}</select></td>
      </tr>
    `);
    $("input[name='FamCount']").val(rowCount);
  });
});
