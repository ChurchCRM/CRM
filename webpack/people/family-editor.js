window.CRM.onLocalesReady(() => {
  const config = window.CRM.familyEditor;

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

  // The button and template exist only on a new family.
  let rowCount = config.memberCount;
  $("#addFamilyMemberRow").on("click", () => {
    rowCount++;
    $("#familyMembersList").append($("#familyMemberTemplate").html().replaceAll("__row__", rowCount));
    $("input[name='FamCount']").val(rowCount);
  });
});
