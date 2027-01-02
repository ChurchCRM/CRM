/**
 * CSV Import — drag-and-drop upload + auto-detected column mapping
 */

import Uppy from "@uppy/core";
import XHRUpload from "@uppy/xhr-upload";
import { buildAdminAPIUrl } from "./api-utils";
import { notifyError } from "./common/notify";
import { initPersonSelect } from "./common/person-select";
import { escapeHtml } from "./utils/escape-html";

$(document).ready(() => {
  const $dropzone = $("#dropzone");
  const $fileInput = $("#csvFile");
  const $fileInfo = $("#fileInfo");
  const $fileName = $("#fileName");
  const $fileSize = $("#fileSize");
  const $form = $("#csv-import-form");
  const $source = $("#import-source");
  const mode = $form.data("import-mode");
  const isRoster = mode === "roster";
  const headers = { "X-CSRF-Token": $form.data("csrf") };
  let lastUploadHeaders = [];
  let lastUploadSource = "";
  let pendingExecuteMapping = null;

  // --- Uppy ---
  const uppy = new Uppy({
    id: "csv-import",
    autoProceed: false,
    restrictions: { maxNumberOfFiles: 1, allowedFileTypes: [".csv", "text/csv"] },
  }).use(XHRUpload, {
    endpoint: buildAdminAPIUrl(`import/${mode}/upload`),
    fieldName: "csvFile",
    withCredentials: true,
    headers,
  });

  uppy.on("upload-success", (_file, response) => {
    // Uppy v5 auto-parses JSON responses into response.body
    const data = response.body;
    if (!data || !Array.isArray(data.headers) || data.headers.length === 0) {
      setStatus("error", i18next.t("Server returned an unexpected response. Please try again."));
      return;
    }
    setStatus("idle");
    lastUploadHeaders = data.headers;
    const savedMappings = loadSavedMapping(mode, lastUploadSource, lastUploadHeaders, data.fields);
    const mergedMappings = { ...data.mappings, ...savedMappings };
    showMappingStep(data.token, data.headers, mergedMappings, data.fields, data.sample, data.samples);
    updateGroupMapping();
    const $groupType = $("#import-group-type").val("").find("option:not(:first)").remove().end();
    for (const [id, name] of Object.entries(data.groupTypes ?? {})) {
      $groupType.append($("<option>").val(id).text(name));
    }
    updateGroupMapping();
  });

  uppy.on("upload-error", (_file, error, response) => {
    // Uppy v5 wraps every non-2xx response in a NetworkError whose message is
    // hardcoded to "This looks like a network error…" regardless of the real
    // HTTP status. The raw xhr is passed as the third arg, so parse the server
    // JSON body ourselves to surface messages like "Your CSV has duplicate
    // column names…" to the user.
    let msg = null;
    const responseText = response?.responseText;
    if (responseText) {
      try {
        const parsed = JSON.parse(responseText);
        if (parsed && typeof parsed.message === "string" && parsed.message.length > 0) {
          msg = parsed.message;
        }
      } catch (_e) {
        // not JSON — fall through
      }
    }
    if (!msg && error && !error.isNetworkError && typeof error.message === "string") {
      msg = error.message;
    }
    setStatus("error", msg || i18next.t("Upload failed. Please check the file and try again."));
  });

  // --- Dropzone ---
  $dropzone.on("click", (e) => {
    if (e.target !== $fileInput[0]) $fileInput[0].click();
  });
  $fileInput.on("click", (e) => e.stopPropagation());
  $fileInput.on("change", function () {
    if (this.files[0]) setFile(this.files[0]);
  });

  $dropzone.on("dragover dragenter", function (e) {
    e.preventDefault();
    e.stopPropagation();
    $(this).addClass("dragover");
  });
  $dropzone.on("dragleave dragend", function (e) {
    e.preventDefault();
    e.stopPropagation();
    $(this).removeClass("dragover");
  });
  $dropzone.on("drop", function (e) {
    e.preventDefault();
    e.stopPropagation();
    $(this).removeClass("dragover");
    const files = e.originalEvent.dataTransfer.files;
    if (files.length > 0) {
      const dt = new DataTransfer();
      dt.items.add(files[0]);
      $fileInput[0].files = dt.files;
      setFile(files[0]);
    }
  });

  function setFile(file) {
    $fileName.text(file.name);
    $fileSize.text(formatSize(file.size));
    $fileInfo.removeClass("d-none");
    $dropzone.addClass("has-file");
  }

  // --- Submit ---
  $("#csv-import-form").on("submit", (e) => {
    e.preventDefault();
    const file = $fileInput[0].files[0];
    if (!file) {
      window.CRM.notify(i18next.t("Please select a CSV file"), { type: "error", delay: 3000 });
      return;
    }
    uppy.cancelAll();
    if (file.size > Number($form.data("max-bytes"))) {
      setStatus("error", $form.data("too-large"));
      return;
    }
    lastUploadSource = isRoster ? "roster" : String($source.val() || "");
    $("#people-import-source-name").text($source.find(":selected").text());
    uppy.addFile({
      name: file.name,
      type: file.type || "text/csv",
      data: file,
      meta: isRoster ? {} : { source: lastUploadSource },
    });
    setStatus("running");
    uppy.upload();
  });

  const mappingSelects = "#mapping-tbody .mapping-select";
  function updateGroupMapping() {
    const withGroups = $(mappingSelects)
      .toArray()
      .some((select) => select.value === "Group");
    $("#group-mapping, #preview-import").toggleClass("d-none", !withGroups && !isRoster);
    $("#execute-import").toggleClass("d-none", withGroups || isRoster);
  }
  $("#mapping-tbody").on("change", ".mapping-select", updateGroupMapping);

  function importRequest(action, reviewUnmatched = false) {
    const token = $("#mapping-token").val();
    const mapping = Object.fromEntries(
      $(mappingSelects)
        .toArray()
        .filter((select) => select.value)
        .map((select) => [select.dataset.header, select.value]),
    );
    if (action === "execute") {
      // Capture the submitted snapshot now, but persist it only when the
      // execute request succeeds (see executeImport), so a failed import
      // does not overwrite a usable remembered mapping.
      pendingExecuteMapping =
        lastUploadHeaders.length > 0
          ? {
              mode,
              source: lastUploadSource,
              headers: [...lastUploadHeaders],
              mapping: Object.fromEntries(
                $(mappingSelects)
                  .toArray()
                  .map((select) => [select.dataset.header, select.value]),
              ),
            }
          : null;
    }
    const groupType = $("#import-group-type").val();
    const resolutions = { ...rosterResolutions };

    const duplicateDecisions = Object.fromEntries(
      $("#duplicate-review-rows select")
        .toArray()
        .filter((select) => select.value)
        .map((select) => [select.dataset.line, select.value === "both" ? "both" : Number(select.value)]),
    );

    const repeatedNameDecisions = Object.fromEntries(
      $("#preview-people-review-rows select[data-repeated-line]")
        .toArray()
        .map((select) => [select.dataset.repeatedLine, select.value]),
    );

    return $.ajax({
      url: buildAdminAPIUrl(`import/${mode}/${action}`),
      type: "POST",
      contentType: "application/json",
      headers,
      data: JSON.stringify({
        token,
        mapping,
        groupType,
        resolutions,
        reviewUnmatched,
        duplicateDecisions,
        repeatedNameDecisions,
      }),
    });
  }

  // Start Over, a new upload, or a newer preview supersedes any earlier in-flight preview response.
  let latestPreviewRequestId = 0;
  function previewRequest(action, reviewUnmatched) {
    const token = $("#mapping-token").val();
    const requestId = ++latestPreviewRequestId;
    const isCurrent = () => requestId === latestPreviewRequestId && $("#mapping-token").val() === token;
    const preview = $.Deferred();
    importRequest(action, reviewUnmatched)
      .done((data) => isCurrent() && preview.resolve(data))
      .fail((xhr) => isCurrent() && preview.reject(xhr));
    return preview.promise();
  }

  let rosterResolutions = {};

  function clearRosterPreviewRows() {
    for (const select of $("#preview-roster-rows select")) {
      select.tomselect?.destroy();
    }
    $("#preview-roster-rows").empty();
  }

  function clearRosterMatches() {
    for (const select of $("#roster-match-rows select")) {
      select.tomselect?.destroy();
    }
    $("#roster-match-rows").empty();
    clearRosterPreviewRows();
    rosterResolutions = {};
  }

  function showRosterMatches(unmatched) {
    const $rows = $("#roster-match-rows");
    for (const { line, person, group } of unmatched) {
      const $row = $("<tr>");
      for (const value of [line, person, group]) {
        $row.append($("<td>").addClass("text-break").text(value));
      }
      const $select = $('<select class="form-select">')
        .attr("data-line", line)
        .attr("aria-label", i18next.t("Select a person for row {{row}}", { row: line }));
      $row.append($("<td>").append($select));
      $rows.append($row);
      initPersonSelect($select[0], { placeholder: i18next.t("Search by name"), plugins: ["clear_button"] });
      $select.on("change", () => {
        if ($select.val()) {
          rosterResolutions[line] = $select.val();
        } else {
          delete rosterResolutions[line];
        }
      });
    }
    $("#mapping-card").addClass("d-none");
    $("#roster-match-card").removeClass("d-none");
  }

  function showPeopleReview({
    reusedPeople,
    ambiguousPeople,
    newNamesakes,
    repeatedNames = [],
    hasUnresolvedGroups = false,
  }) {
    const $rows = $("#preview-people-review-rows").empty();
    const repeatedName = i18next.t("Name repeated in the file. Row will be skipped.");
    const existingName = i18next.t("Name already in ChurchCRM. Row will be skipped.");
    const sharedExternalId = i18next.t("External Person ID matches multiple people in ChurchCRM. Row will be skipped.");
    const ambiguousMatch = i18next.t("Ambiguous match in ChurchCRM. Row will be skipped.");
    const newNamesake = i18next.t("Name already in ChurchCRM. A new person will be added.");
    const people = [
      ...reusedPeople.map(({ line, name, matchedName, personId, matchedLine }) => ({
        line,
        name,
        match:
          matchedLine === null
            ? i18next.t("{{name}} (person ID {{id}})", {
                name: matchedName,
                id: personId,
                interpolation: { escapeValue: false },
              })
            : i18next.t("{{name}} (CSV row {{row}})", {
                name: matchedName,
                row: matchedLine,
                interpolation: { escapeValue: false },
              }),
      })),
      ...ambiguousPeople.map((person) => ({
        line: person.line,
        name: person.name,
        match:
          [
            person.repeatedName ? repeatedName : null,
            person.existingName ? existingName : null,
            person.sharedExternalId ? sharedExternalId : null,
          ]
            .filter(Boolean)
            .join(" ") || ambiguousMatch,
      })),
      ...newNamesakes.map(({ line, name }) => ({ line, name, match: newNamesake })),
      ...repeatedNames.map(({ line, name, firstLine }) => ({ line, name, firstLine })),
    ];
    for (const entry of people.sort((first, second) => first.line - second.line)) {
      const $row = $("<tr>");
      $row.append($("<td>").addClass("text-break").text(entry.line));
      $row.append($("<td>").addClass("text-break").text(entry.name));
      if (entry.firstLine !== undefined) {
        const $select = $('<select class="form-select form-select-sm">')
          .attr("data-repeated-line", entry.line)
          .attr("aria-label", i18next.t("Choose whether row {{row}} is the same person", { row: entry.line }))
          .append($("<option>").val("separate").text(i18next.t("Separate people")))
          .append(
            $("<option>")
              .val("same")
              .text(i18next.t("Same person (CSV row {{row}})", { row: entry.firstLine })),
          );
        $row.append($("<td>").append($select));
      } else {
        $row.append($("<td>").addClass("text-break").text(entry.match));
      }
      $rows.append($row);
    }
    const hasRetryGuidance = ambiguousPeople.length > 0 || newNamesakes.length > 0 || hasUnresolvedGroups;
    $("#preview-people-review").toggleClass("d-none", people.length === 0 && !hasRetryGuidance);
    $("#preview-people-review-table").toggleClass("d-none", people.length === 0);
    $("#preview-ambiguous-people-help").toggleClass("d-none", !hasRetryGuidance);
    $("#preview-repeated-name-help").toggleClass(
      "d-none",
      !ambiguousPeople.some(({ repeatedName: repeated }) => repeated),
    );
    $("#preview-existing-name-help").toggleClass(
      "d-none",
      !ambiguousPeople.some(({ existingName: existing }) => existing),
    );
    $("#preview-shared-external-id-help").toggleClass(
      "d-none",
      !ambiguousPeople.some(({ sharedExternalId: shared }) => shared),
    );
    $("#preview-new-namesake-help").toggleClass("d-none", newNamesakes.length === 0);
  }

  function showRowTable(selector, rows, fields) {
    const $rows = $(`${selector} tbody`).empty();
    for (const row of rows) {
      const $row = $("<tr>");
      for (const field of fields) {
        $row.append($("<td>").addClass("text-break").text(row[field]));
      }
      $rows.append($row);
    }
    $(selector).toggleClass("d-none", rows.length === 0);
  }

  const teacherFields = ["line", "name", "group", "ministryName", "teamName"];

  function updateDuplicateReview() {
    const incomplete = $("#duplicate-review-rows select")
      .toArray()
      .some((select) => !select.value);
    $("#execute-group-import").prop("disabled", incomplete);
  }

  function showDuplicateReview(duplicates) {
    const $rows = $("#duplicate-review-rows").empty();
    for (const { line, name, exact, nameFromSaved, candidates } of duplicates) {
      const $row = $("<tr>");
      for (const value of [line, name]) {
        $row.append($("<td>").addClass("text-break").text(value));
      }
      const $matches = $("<ul>").addClass("list-unstyled mb-0");
      const recommendation = candidates.length === 1 ? String(candidates[0].id) : "both";
      const $select = $('<select class="form-select">')
        .attr("data-line", line)
        .attr("data-recommendation", recommendation)
        .attr("aria-label", i18next.t("Choose an action for row {{row}}", { row: line }))
        .append($("<option>").val("").text(i18next.t("Select an Action")));
      const actions = [];
      for (const { id, name: matchedName, evidence, matchedOn } of candidates) {
        const person = i18next.t("{{name}} (person ID {{id}})", {
          name: matchedName,
          id,
          interpolation: { escapeValue: false },
        });
        // Literal keys so translation extraction finds each one.
        const options = { value: evidence, interpolation: { escapeValue: false } };
        const reasons = {
          externalId: () => i18next.t("Same External Person ID: {{value}}", options),
          email: () => i18next.t("Same email address: {{value}}", options),
          phone: () => i18next.t("Same phone number: {{value}}", options),
        };
        const reason = reasons[matchedOn]?.() ?? evidence;
        $matches.append($("<li>").addClass("text-break").text(`${person} · ${reason}`));
        actions.push([
          String(id),
          exact ? i18next.t("Update Existing Record") : i18next.t("Use existing record (person ID {{id}})", { id }),
        ]);
      }
      // A row with a blank name cell can only update the person its ID names.
      if (!nameFromSaved) {
        actions.push(["both", i18next.t("Keep Both")]);
      }
      for (const [value, action] of actions) {
        const label = value === recommendation ? i18next.t("{{action}} (recommended)", { action }) : action;
        $select.append($("<option>").val(value).text(label));
      }
      $row.append($("<td>").append($matches), $("<td>").append($select));
      $rows.append($row);
    }
    $("#duplicate-update-warning").toggleClass("d-none", !duplicates.some((duplicate) => duplicate.exact));
    $("#duplicate-review").toggleClass("d-none", duplicates.length === 0);
    updateDuplicateReview();
  }

  $("#duplicate-review-rows").on("change", "select", updateDuplicateReview);
  $("#accept-duplicate-recommendations").on("click", () => {
    for (const select of $("#duplicate-review-rows select")) {
      select.value = select.dataset.recommendation;
    }
    updateDuplicateReview();
  });

  function showGroupPreview(data) {
    const newGroups = data.newGroups ?? [];
    const unresolved = data.unresolved ?? [];
    showRowTable("#preview-blocked-teachers", data.blockedTeachers ?? [], teacherFields);
    showRowTable("#preview-unknown-roles", data.unknownRoles ?? [], ["line", "name", "group", "role"]);
    const $names = $("#preview-group-names").empty();
    for (const name of newGroups) {
      $names.append($("<li>").text(name));
    }
    $("#preview-new-groups").toggleClass("d-none", newGroups.length === 0);
    $("#preview-existing-groups").toggleClass("d-none", !data.newGroups || newGroups.length > 0);
    $("#preview-unresolved-groups")
      .toggleClass("d-none", unresolved.length === 0)
      .text(i18next.t("Rows with unresolved groups: {{rows}}", { rows: unresolved.join(", ") }));
    const unresolvedDetails = data.unresolvedDetails ?? [];
    const $details = $("#preview-unresolved-group-details").empty();
    for (const { line, group, message } of unresolvedDetails) {
      const label = group
        ? i18next.t("Row {{row}} ({{group}}): {{message}}", { row: line, group, message })
        : i18next.t("Row {{row}}: {{message}}", { row: line, message });
      $details.append($("<li>").addClass("text-break").text(label));
    }
    $details.toggleClass("d-none", unresolvedDetails.length === 0);
    if (isRoster) {
      const $rows = $("#preview-roster-groups").empty();
      for (const group of data.groups) {
        const $row = $("<tr>");
        const status = group.id === null ? i18next.t("Create Group") : i18next.t("Existing Group");
        for (const text of [group.name, status, group.membershipsAdded, group.membershipsSkipped]) {
          $row.append($("<td>").addClass("text-break").text(text));
        }
        $rows.append($row);
      }
      clearRosterPreviewRows();
      const rowPreview = data.rowPreview ?? [];
      const roleLabels = {
        Student: () => i18next.t("Student"),
        Teacher: () => i18next.t("Teacher"),
        Member: () => i18next.t("Member"),
      };
      const statusLabels = {
        add: () => i18next.t("Add"),
        skip_existing: () => i18next.t("Already a member"),
        blocked_teacher: () => i18next.t("Skipped (teacher managed in Ministries)"),
      };
      const $detailRows = $("#preview-roster-rows");
      for (const { line, personId, personName, group, role, status } of rowPreview) {
        const $row = $("<tr>");
        $row.append($("<td>").text(line));
        const $select = $('<select class="form-select form-select-sm">')
          .attr("data-line", line)
          .attr("aria-label", i18next.t("Change matched person for row {{row}}", { row: line }))
          .append($("<option>").val(String(personId)).prop("selected", true).text(personName));
        $row.append($("<td>").append($select));
        $row.append($("<td>").addClass("text-break").text(group));
        $row.append(
          $("<td>")
            .addClass("text-break")
            .text(Object.hasOwn(roleLabels, role) ? roleLabels[role]() : role),
        );
        $row.append(
          $("<td>")
            .addClass("text-break")
            .text(Object.hasOwn(statusLabels, status) ? statusLabels[status]() : status),
        );
        $detailRows.append($row);
        initPersonSelect($select[0], { placeholder: i18next.t("Search by name") });
        $select.on("change", () => {
          const selected = $select.val();
          if (!selected) return;
          rosterResolutions[line] = selected;
          $("#execute-group-import").prop("disabled", true);
          previewRequest("preview", true)
            .done((updated) => showGroupPreview(updated))
            .fail((xhr) => {
              $("#execute-group-import").prop("disabled", true);
              showImportError(xhr);
            });
        });
      }
      $("#execute-group-import").prop("disabled", false);
      $("#preview-roster-rows-section").toggleClass("d-none", rowPreview.length === 0);
      $("#preview-unmatched-people")
        .toggleClass("d-none", data.unmatched.length === 0)
        .text(
          i18next.t("Rows to skip because no person was matched: {{rows}}", {
            rows: data.unmatched.map(({ line }) => line).join(", "),
          }),
        );
      $("#edit-roster-matches").toggleClass("d-none", $("#roster-match-rows").children().length === 0);
    } else {
      const duplicates = data.duplicates ?? [];
      const exactLines = new Set(duplicates.filter(({ exact }) => exact).map(({ line }) => line));
      showPeopleReview({
        reusedPeople: (data.reusedPeople ?? []).filter(({ line }) => !exactLines.has(line)),
        ambiguousPeople: data.ambiguousPeople ?? [],
        newNamesakes: data.newNamesakes ?? [],
        repeatedNames: data.repeatedNames ?? [],
        hasUnresolvedGroups: unresolved.length > 0,
      });
      showDuplicateReview(duplicates);
    }
    $("#mapping-card, #roster-match-card").addClass("d-none");
    $("#group-preview-card").removeClass("d-none");
    if (data.duplicates?.length) $("#duplicate-review-title").trigger("focus");
  }

  $("#preview-import, #preview-resolved-roster").on("click", function () {
    const $button = $(this).prop("disabled", true);
    const resolved = this.id === "preview-resolved-roster";
    if (!resolved) clearRosterMatches();
    previewRequest(isRoster ? "preview" : "preview-groups", resolved)
      .done((data) => {
        if (isRoster && !resolved && data.unmatched.length > 0) {
          showRosterMatches(data.unmatched);
        } else {
          showGroupPreview(data);
        }
      })
      .fail(showImportError)
      .always(() => $button.prop("disabled", false));
  });
  $(".edit-import-mapping").on("click", () => {
    latestPreviewRequestId++;
    clearRosterMatches();
    $("#duplicate-review-rows").empty();
    $("#group-preview-card, #roster-match-card").addClass("d-none");
    $("#mapping-card").removeClass("d-none");
  });
  $("#edit-roster-matches").on("click", () => {
    latestPreviewRequestId++;
    // A person changed on the roster preview updates rosterResolutions but
    // not the matching control built earlier, so returning here would still
    // show the old person (#14754). Capture the preview's current person
    // (id and display name) per line before its rows are cleared, then
    // populate each matching control from that latest selection.
    const latestPreviewPeople = {};
    for (const select of $("#preview-roster-rows select")) {
      const selected = select.selectedOptions?.[0];
      if (select.value && selected) {
        latestPreviewPeople[select.dataset.line] = { id: select.value, name: selected.textContent };
      }
    }
    clearRosterPreviewRows();
    for (const select of $("#roster-match-rows select")) {
      const latest = latestPreviewPeople[select.dataset.line];
      if (!latest || String(rosterResolutions[select.dataset.line] ?? "") !== String(latest.id)) continue;
      if (select.value === String(latest.id)) continue;
      if (select.tomselect) {
        select.tomselect.addOption({ objid: latest.id, text: latest.name });
        select.tomselect.setValue(latest.id, true);
      } else {
        $(select).append($("<option>").val(String(latest.id)).text(latest.name)).val(String(latest.id));
      }
    }
    $("#group-preview-card").addClass("d-none");
    $("#roster-match-card").removeClass("d-none");
  });

  $("#execute-import, #execute-group-import").on("click", function () {
    if (
      !$(mappingSelects)
        .toArray()
        .some((select) => select.value)
    ) {
      notifyError(i18next.t("Please map at least one column before importing"));
      return;
    }
    const fields = $(mappingSelects)
      .toArray()
      .map((select) => select.value);
    if (!isRoster && !(fields.includes("FirstName") && fields.includes("LastName"))) {
      notifyError(
        i18next.t("Map a column to First Name and a column to Last Name. Rows without both names cannot be imported."),
      );
      return;
    }

    const $button = $(this).prop("disabled", true);
    if (this.id === "execute-import") {
      previewRequest("preview-groups")
        .done((data) => {
          if (data.duplicates?.length || data.repeatedNames?.length) {
            showGroupPreview(data);
            $button.prop("disabled", false);
          } else {
            executeImport($button);
          }
        })
        .fail((xhr) => {
          showImportError(xhr);
          $button.prop("disabled", false);
        });
      return;
    }
    executeImport($button);
  });

  function executeImport($button) {
    importRequest("execute")
      .done((data) => {
        if (pendingExecuteMapping) {
          saveMapping(
            pendingExecuteMapping.mode,
            pendingExecuteMapping.source,
            pendingExecuteMapping.headers,
            pendingExecuteMapping.mapping,
          );
          pendingExecuteMapping = null;
        }
        $("#mapping-card, #group-preview-card").addClass("d-none");
        setStatus("idle");
        $("#summary-imported").text(data.imported);
        $("#summary-updated").text(data.updated ?? 0);
        $("#summary-household-notice").toggleClass("d-none", !(data.updated > 0));
        $("#summary-families").text(data.families);
        $("#summary-skipped").text(data.skipped ?? 0);
        $("#group-summary").toggleClass("d-none", data.membershipsAdded === undefined);
        $("#summary-memberships-added").text(data.membershipsAdded);
        $("#summary-memberships-skipped").text(data.membershipsSkipped);
        $("#summary-groups-created").text(data.groupsCreated);
        $("#summary-unresolved-groups").text(data.unresolvedGroupRows);
        $("#summary-unmatched-people").text(data.unmatchedPeopleRows?.length);
        showRowTable("#summary-blocked-teachers", data.blockedTeachers ?? [], teacherFields);
        $("#duplicate-summary").toggleClass("d-none", data.duplicatesFound === undefined);
        $("#summary-duplicates-found").text(data.duplicatesFound);
        $("#summary-duplicates-existing").text(data.duplicatesUsedExisting);
        $("#summary-duplicates-kept").text(data.duplicatesKeptBoth);
        const unusedValues = data.unusedValues ?? [];
        const unusedTotal = Number(data.unusedValuesTotal ?? unusedValues.length);
        if ($("#summary-unused-values").length) {
          $("#summary-unused-notice").text(
            unusedTotal === 1
              ? i18next.t("This import could not use 1 value from the file. It is listed below.")
              : i18next.t("This import could not use {{count}} values from the file. They are listed below.", {
                  count: unusedTotal,
                }),
          );
          $("#summary-unused-shown")
            .text(
              i18next.t("Showing the first {{shown}} of {{total}}.", {
                shown: unusedValues.length,
                total: unusedTotal,
              }),
            )
            .toggleClass("d-none", unusedTotal <= unusedValues.length);
          showRowTable("#summary-unused-values", unusedValues, ["line", "name", "field", "value", "problem"]);
        }
        const $check = $("#summary-check-import");
        $check.attr("href", $check.data("batch-url") + Number(data.batchId));
        $("#summary-card").removeClass("d-none");
      })
      .fail((xhr) => {
        pendingExecuteMapping = null;
        if (Array.isArray(xhr.responseJSON?.rowErrors) && xhr.responseJSON.rowErrors.length > 0) {
          // The file has to be corrected and uploaded again, so keep the row list
          // on screen until it is dismissed and return to the upload step.
          const msg = xhr.responseJSON?.message || i18next.t("Import failed. Please try again.");
          window.CRM.notify(escapeHtml(msg), { type: "error", delay: 0 });
          resetImport();
          return;
        }
        showImportError(xhr);
      })
      .always(() => $button.prop("disabled", false));
  }

  // --- Start Over ---
  function resetImport() {
    $.ajax({ url: buildAdminAPIUrl(`import/${mode}/discard`), type: "POST", headers });
    uppy.cancelAll();
    $("#mapping-token").val("");
    $("#execute-import, #preview-import, #preview-resolved-roster").prop("disabled", false);
    clearRosterMatches();
    $("#duplicate-review-rows").empty();
    $fileInput.val("");
    $fileInfo.addClass("d-none");
    $dropzone.removeClass("has-file");
    $("#mapping-card, #summary-card, #group-preview-card, #roster-match-card").addClass("d-none");
    $("#upload-card").removeClass("d-none");
    setStatus("idle");
  }
  $("#restart-import").on("click", resetImport);
  $("#restart-import-summary").on("click", resetImport);
});

function showImportError(xhr) {
  notifyError(window.CRM.escapeHtml(xhr.responseJSON?.message || i18next.t("Import failed. Please try again.")));
}

function mappingStorageKey(mode, source, csvHeaders) {
  const normalizedHeaders = [...csvHeaders].map((h) => String(h)).sort();
  return `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify(normalizedHeaders)}`;
}

function loadSavedMapping(mode, source, csvHeaders, fields) {
  try {
    const raw = window.localStorage.getItem(mappingStorageKey(mode, source, csvHeaders));
    if (!raw) return {};
    const parsed = JSON.parse(raw);
    if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) return {};
    const validFields = new Set(fields.map((f) => (typeof f === "string" ? f : f.key)));
    const headerSet = new Set(csvHeaders);
    return Object.fromEntries(
      Object.entries(parsed).filter(
        ([header, field]) => headerSet.has(header) && (field === "" || validFields.has(field)),
      ),
    );
  } catch {
    return {};
  }
}

function saveMapping(mode, source, csvHeaders, mapping) {
  try {
    window.localStorage.setItem(mappingStorageKey(mode, source, csvHeaders), JSON.stringify(mapping));
  } catch {
    // Ignore storage quota or disabled-storage errors; mapping recall is optional.
  }
}

// --- Mapping step ---
function showMappingStep(token, headers, mappings, fields, sample, samples) {
  $("#upload-card").addClass("d-none");
  $("#mapping-card").removeClass("d-none");

  const $tbody = $("#mapping-tbody").empty();

  // Normalize fields: backend may send either a flat string[] (older) or {key,label,group}[].
  // Group entries by `group` so we can render <optgroup>s while preserving source order.
  const normalized = fields.map((f) => (typeof f === "string" ? { key: f, label: f, group: i18next.t("Fields") } : f));
  const grouped = [];
  const groupIndex = new Map();
  normalized.forEach((f) => {
    if (!groupIndex.has(f.group)) {
      groupIndex.set(f.group, grouped.length);
      grouped.push({ group: f.group, items: [] });
    }
    grouped[groupIndex.get(f.group)].items.push(f);
  });

  headers.forEach((header) => {
    const mapped = mappings[header] || null;
    const sampleValues = samples?.[header] ?? (sample?.[header] ? [sample[header]] : []);
    const rowClass = mapped ? "bg-success-lt" : "bg-warning-lt";
    const badge = mapped
      ? `<span class="badge bg-success-lt text-success"><i class="fa-solid fa-check me-1"></i>${i18next.t("Matched")}</span>`
      : `<span class="badge bg-warning-lt text-warning"><i class="fa-solid fa-triangle-exclamation me-1"></i>${i18next.t("Needs a Match")}</span>`;

    const $select = $('<select class="form-control form-control-sm mapping-select">').attr("data-header", header);
    $select.append(
      $("<option>")
        .val("")
        .text(`— ${i18next.t("Ignore")} —`),
    );
    grouped.forEach(({ group, items }) => {
      const $group = $("<optgroup>").attr("label", group);
      items.forEach((f) => {
        $group.append(
          $("<option>")
            .val(f.key)
            .text(f.label)
            .prop("selected", f.key === mapped),
        );
      });
      $select.append($group);
    });

    const $row = $(`<tr class="${rowClass}">`);
    $("<td>").append($("<code>").text(header)).appendTo($row);
    $("<td>")
      .append(sampleValues.map((value) => $("<small>").addClass("text-muted d-block text-break").text(value)))
      .appendTo($row);
    $("<td>").html(badge).appendTo($row);
    $("<td>").append($select).appendTo($row);

    $tbody.append($row);
  });

  // Manual override styling
  $("#mapping-tbody")
    .off("change.mappingStatus", ".mapping-select")
    .on("change.mappingStatus", ".mapping-select", function () {
      const $row = $(this).closest("tr");
      $row.removeClass("bg-success-lt bg-warning-lt bg-secondary-lt");
      const val = $(this).val();
      if (val) {
        $row.addClass("bg-success-lt");
        $row
          .find(".badge")
          .replaceWith(
            `<span class="badge bg-primary-lt text-primary"><i class="fa-solid fa-pen me-1"></i>${i18next.t("Chosen by You")}</span>`,
          );
      } else {
        $row.addClass("bg-secondary-lt");
        $row
          .find(".badge")
          .replaceWith(`<span class="badge bg-secondary-lt text-secondary">${i18next.t("Skipped")}</span>`);
      }
    });

  $("#mapping-token").val(token);
}

function formatSize(bytes) {
  if (bytes === 0) return "0 Bytes";
  const k = 1024;
  const sizes = ["Bytes", "KB", "MB", "GB"];
  const i = Math.floor(Math.log(bytes) / Math.log(k));
  return `${parseFloat((bytes / k ** i).toFixed(2))} ${sizes[i]}`;
}

function setStatus(status, errorMessage) {
  $("#status-card").toggleClass("d-none", status === "idle");
  $("#statusRunning, #statusError").addClass("d-none");
  if (status === "running") $("#statusRunning").removeClass("d-none");
  if (status === "error") {
    if (errorMessage) $("#errorMessage").text(errorMessage);
    $("#statusError").removeClass("d-none");
  }
}
