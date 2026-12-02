$(document).ready(function () {
  // Initialize Country and State dropdowns using DropdownManager
  DropdownManager.initializeCountryState("Country", "State", {
    userSelected: $("#Country").data("user-selected"),
    systemDefault: $("#Country").data("system-default"),
    stateOptionDivId: "stateOptionDiv",
    stateInputDivId: "stateInputDiv",
    stateTextboxId: "StateTextbox",
  });

  // Update state type field when state dropdown visibility changes
  $(document).on("change", "#State", function () {
    const stateSelect = $("#State");
    if (stateSelect.find("option").length > 1) {
      $("#stateType").val("dropDown");
    } else {
      $("#stateType").val("input");
    }
  });

  // Optional second address (#9743) — same country/state cascade as the primary
  // address. The country select has no blank option, so it falls back to the
  // installation default; FamilyEditor.php discards the whole block on save when
  // no street line or city was entered, so a blank second address stays blank.
  DropdownManager.initializeCountryState("SecondCountry", "SecondState", {
    userSelected: $("#SecondCountry").data("user-selected"),
    systemDefault: $("#SecondCountry").data("system-default"),
    stateOptionDivId: "secondStateOptionDiv",
    stateInputDivId: "secondStateInputDiv",
    stateTextboxId: "SecondStateTextbox",
  });

  $(document).on("change", "#SecondState", function () {
    const secondStateSelect = $("#SecondState");
    if (secondStateSelect.find("option").length > 1) {
      $("#secondStateType").val("dropDown");
    } else {
      $("#secondStateType").val("input");
    }
  });

  // Convenience only — the server enforces the same rule. The flag is meaningless
  // until a second address line or city has been entered.
  const syncSecondIsMailingState = function () {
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

  // Initialize phone mask toggles FIRST, before applying masks globally
  // This ensures phone fields with "No format" checked don't get masked
  if (window.CRM.formUtils && window.CRM.formUtils.initializeAllPhoneMaskToggles) {
    window.CRM.formUtils.initializeAllPhoneMaskToggles();
  }

  // Apply inputmask to non-phone fields (fields without a "No format" checkbox)
  $("[data-mask]").inputmask();

  // Add Family Member Row functionality
  if (window.CRM.initialFamilyMemberCount !== undefined) {
    let rowCount = window.CRM.initialFamilyMemberCount;

    $("#addFamilyMemberRow").click(function () {
      rowCount++;

      // Build role options
      let roleOptions = '<option value="0">' + window.CRM.i18n.selectRole + "</option>";
      window.CRM.familyRoles.forEach(function (role) {
        roleOptions += '<option value="' + role.id + '">' + window.CRM.escapeHtml(role.name) + "</option>";
      });

      // Build month options
      let monthOptions = '<option value="0">' + window.CRM.i18n.unknown + "</option>";
      for (let m = 1; m <= 12; m++) {
        let monthVal = m < 10 ? "0" + m : m;
        monthOptions += '<option value="' + monthVal + '">' + window.CRM.i18n.months[m - 1] + "</option>";
      }

      // Build day options
      let dayOptions = '<option value="0">' + window.CRM.i18n.unknownDay + "</option>";
      for (let d = 1; d <= 31; d++) {
        let dayVal = d < 10 ? "0" + d : d;
        dayOptions += '<option value="' + dayVal + '">' + d + "</option>";
      }

      // Build classification options
      let classOptions = '<option value="0">' + window.CRM.i18n.unassigned + "</option>";
      classOptions += '<option value="" disabled>-----------------------</option>';
      window.CRM.classifications.forEach(function (cls) {
        classOptions += '<option value="' + cls.id + '">' + window.CRM.escapeHtml(cls.name) + "</option>";
      });

      let gradeOptions = '<option value="">' + window.CRM.i18n.unassigned + "</option>";
      (window.CRM.grades || []).forEach(function (grade) {
        gradeOptions += '<option value="' + Number(grade.id) + '">' + window.CRM.escapeHtml(grade.name) + "</option>";
      });

      let newRow = `
                <tr>
                    <td>
                        <input type="hidden" name="PersonID${rowCount}" value="">
                        <input name="FirstName${rowCount}" type="text" value="" class="form-control form-control-sm">
                    </td>
                    <td><input name="MiddleName${rowCount}" type="text" value="" class="form-control form-control-sm"></td>
                    <td><input name="LastName${rowCount}" type="text" value="" class="form-control form-control-sm"></td>
                    <td><input name="Suffix${rowCount}" type="text" value="" class="form-control form-control-sm family-suffix-input"></td>
                    <td>
                        <select name="Gender${rowCount}" class="form-control form-control-sm">
                            <option value="0">${window.CRM.i18n.selectGender}</option>
                            <option value="1">${window.CRM.i18n.male}</option>
                            <option value="2">${window.CRM.i18n.female}</option>
                        </select>
                    </td>
                    <td><select name="Role${rowCount}" class="form-control form-control-sm">${roleOptions}</select></td>
                    <td><select name="BirthMonth${rowCount}" class="form-control form-control-sm">${monthOptions}</select></td>
                    <td><select name="BirthDay${rowCount}" class="form-control form-control-sm">${dayOptions}</select></td>
                    <td><input name="BirthYear${rowCount}" type="text" value="" class="form-control form-control-sm family-birth-year-input" maxlength="4"></td>
                    <td><select name="Classification${rowCount}" class="form-control form-control-sm">${classOptions}</select></td>
                    <td><select name="Grade${rowCount}" class="form-control form-control-sm">${gradeOptions}</select></td>
                </tr>
            `;

      $("#familyMembersTbody").append(newRow);

      // Update FamCount hidden field
      $("input[name='FamCount']").val(rowCount);
    });
  }
});
