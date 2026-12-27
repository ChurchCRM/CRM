window.CRM.onLocalesReady(() => {
  window.DropdownManager.initializeCountryState("Country", "State", {
    userSelected: $("#Country").data("user-selected"),
    systemDefault: $("#Country").data("system-default"),
    stateOptionDivId: "stateOptionDiv",
    stateInputDivId: "stateInputDiv",
    stateTextboxId: "StateTextbox",
  });

  const groupElement = document.getElementById("groupIds");
  if (groupElement && !groupElement.tomselect) {
    new TomSelect(groupElement);
  }

  $("#IsDeceased").on("change", function () {
    const isDeceased = $(this).is(":checked");
    $("#DeceasedDateGroup").toggleClass("d-none", !isDeceased);
    if (!isDeceased) {
      $("#DateDeceased").val("");
    }
  });

  // Phone fields with "No format" checked keep the number as typed, so the toggles go before the masks.
  window.CRM.formUtils.initializePhoneMaskToggles([
    { checkboxName: "NoFormat_HomePhone", inputName: "HomePhone" },
    { checkboxName: "NoFormat_WorkPhone", inputName: "WorkPhone" },
    { checkboxName: "NoFormat_CellPhone", inputName: "CellPhone" },
    ...window.CRM.personEditor.customPhoneFields,
  ]);
  $("[data-mask]").inputmask();

  const familyElement = document.getElementById("familyId");
  if (familyElement && !familyElement.tomselect) {
    new TomSelect(familyElement);
  }
});
