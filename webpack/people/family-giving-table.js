/**
 * Pledges & Payments table on the family view: fiscal-year and type pills,
 * the YTD badge and totals, and deleting a pledge or payment.
 */
export function initFamilyGivingTable() {
  const $ = window.$;
  // Pledges & Payments table — init after ensuring both types are returned by API
  if ($("#pledge-payment-v2-table").length) {
    // Build the ajax URL, always sending fyid explicitly (including 0 for All
    // Time). The API distinguishes fyid=0 ("All Time", no date filter at all)
    // from an absent fyid param (falls back to the user's ShowSince
    // preference) — this client always has a resolved value (current FY by
    // default, or an explicit selection), so it must never omit the param,
    // or an explicit All-Time selection would silently be reinterpreted
    // server-side as "nothing selected, use ShowSince".
    function getPledgeAjaxUrl(fyid) {
      const base = `${window.CRM.root}/api/payments/family/${window.CRM.currentFamily}/list`;
      return `${base}?fyid=${fyid}`;
    }

    // Determine initial FY from URL param, falling back to the active pill's data-fy
    // (the active pill is set server-side to the current FY by default).
    // Must distinguish an ABSENT fyid param (fall back to current FY) from an
    // EXPLICIT fyid=0 (All Time) — `parseInt(...) || activePillFy` treated 0 as
    // falsy and silently reverted an explicit All-Time selection back to the
    // current FY on refresh or when opening a copied/bookmarked URL.
    const urlParams = new URLSearchParams(window.location.search);
    const activePillFy = parseInt($(".pledge-fy-pill.active").data("fy") || "0", 10) || 0;
    // Use rawFyid-null check rather than parseInt()|| to correctly preserve
    // an explicit fyid=0 (All Time): parseInt("0") is falsy and would
    // incorrectly revert to activePillFy on refresh.
    const rawFyid = urlParams.get("fyid");
    let initialFyid = rawFyid !== null ? parseInt(rawFyid, 10) : activePillFy;

    // If the resolved FY doesn't correspond to any rendered pill (e.g. a
    // stale bookmark for a fiscal year this family has no history in), fall
    // back to the current-FY default for BOTH the fetched data and the
    // highlighted pill — rather than fetching data for a mismatched FY while
    // a different pill (previously: whichever pill happened to be first,
    // i.e. All Time) lit up as if it were active.
    // Also fix the browser URL so a refresh doesn't loop the same mismatch.
    if (initialFyid !== 0 && !$(`.pledge-fy-pill[data-fy='${initialFyid}']`).length) {
      initialFyid = activePillFy;
      // Correct the URL so refreshing/sharing doesn't loop the same mismatch.
      const fixParams = new URLSearchParams(window.location.search);
      fixParams.set("fyid", String(initialFyid));
      window.history.replaceState({}, "", `${window.location.pathname}?${fixParams.toString()}`);
    }

    const dataTableConfig = {
      ajax: {
        url: getPledgeAjaxUrl(initialFyid),
        dataSrc: "data",
      },
      columns: [
        {
          title: i18next.t("Type"),
          data: "PledgeOrPayment",
          render: (data) => {
            const color = data === "Pledge" ? "blue" : "green";
            const icon = data === "Pledge" ? "fa-hand-holding-dollar" : "fa-money-bill-wave";
            return `<span class="badge bg-${color}-lt text-${color}"><i class="fa-solid ${icon} me-1"></i>${data}</span>`;
          },
        },
        { title: i18next.t("Fund"), data: "Fund" },
        {
          title: i18next.t("Given by"),
          data: "GivenBy",
          render: (data, type) => {
            if (type !== "display") {
              return data || "";
            }
            return data
              ? window.CRM.escapeHtml(data)
              : `<span class="text-body-secondary">${window.CRM.escapeHtml(i18next.t("Household"))}</span>`;
          },
        },
        { title: i18next.t("Date"), type: "date", data: "Date" },
        {
          title: i18next.t("Amount"),
          type: "num",
          data: "Amount",
          className: "text-end",
          render: (data, type, row) => {
            if (type === "display") {
              const amount = window.CRM.currency.format(data);
              return row.Method === "NONCASH"
                ? `${amount}<div class="small text-body-secondary">${window.CRM.escapeHtml(i18next.t("The giver's estimate"))}</div>`
                : amount;
            }
            return parseFloat(data || 0);
          },
        },
        { title: i18next.t("Fiscal Year"), data: "FormattedFY" },
        {
          title: i18next.t("Method"),
          data: "Method",
          // Comment arrives HTML-escaped from the API.
          render: (data, type, row) =>
            data === "NONCASH"
              ? i18next.t("Gift in kind: {{description}}", {
                  description: row.Comment || "",
                  interpolation: { escapeValue: false },
                })
              : window.CRM.escapeHtml(data ?? ""),
        },
        { title: i18next.t("Comment"), data: "Comment" },
        {
          width: "40px",
          sortable: false,
          title: "",
          data: "GroupKey",
          className: "all no-export",
          render: (_data, _type, row) => {
            const section = row.PledgeOrPayment === "Payment" ? "payment" : "pledge";
            const editUrl = `${window.CRM.root}/finance/${section}/${encodeURIComponent(row.GroupKey)}/edit`;
            return (
              '<div class="dropdown">' +
              '<button class="btn btn-sm btn-ghost-secondary" data-bs-toggle="dropdown" data-bs-display="static"><i class="fa-solid fa-ellipsis-vertical"></i></button>' +
              '<div class="dropdown-menu dropdown-menu-end">' +
              '<a class="dropdown-item" href="' +
              editUrl +
              '"><i class="fa-solid fa-pen me-2"></i>' +
              i18next.t("Edit") +
              "</a>" +
              '<button type="button" class="dropdown-item text-danger pledge-delete-btn" data-group-key="' +
              row.GroupKey.replace(/"/g, "&quot;") +
              '"><i class="fa-solid fa-trash-can me-2"></i>' +
              i18next.t("Delete") +
              "</button>" +
              "</div></div>"
            );
          },
          searchable: false,
        },
      ],
    };
    dataTableConfig.order = [[dataTableConfig.columns.findIndex((column) => column.data === "Date"), "desc"]];
    $.extend(dataTableConfig, window.CRM.plugin.dataTable);

    // Update the YTD badge and summary row from current DataTable rows
    function updateGivingSummary(table) {
      let totalPledged = 0;
      let totalPaid = 0;
      table
        .rows({ filter: "applied" })
        .data()
        .each((row) => {
          const amt = parseFloat(row.Amount) || 0;
          if (row.PledgeOrPayment === "Pledge") {
            totalPledged += amt;
          } else {
            totalPaid += amt;
          }
        });

      // Summary row
      const hasSomeData = totalPledged > 0 || totalPaid > 0;
      if (hasSomeData) {
        $("#giving-total-pledged").text(window.CRM.currency.format(totalPledged));
        $("#giving-total-paid").text(window.CRM.currency.format(totalPaid));
        $("#giving-summary-row").removeClass("d-none");
      } else {
        $("#giving-summary-row").addClass("d-none");
      }
    }

    // Update YTD badge from full dataset (always current-FY payments)
    function updateYTDBadge(allData, currentFY) {
      let ytdTotal = 0;
      allData.each((row) => {
        if (row.PledgeOrPayment === "Payment" && row.FormattedFY === currentFY) {
          ytdTotal += parseFloat(row.Amount) || 0;
        }
      });
      if (ytdTotal > 0) {
        $("#ytd-total-badge")
          .text(`${i18next.t("YTD")} ${window.CRM.currency.format(ytdTotal)}`)
          .removeClass("d-none");
      }
    }

    // Force both types visible in API, then init DataTable
    Promise.all([
      window.CRM.APIRequest({
        method: "POST",
        path: `user/${window.CRM.userId}/setting/finance.show.pledges`,
        dataType: "json",
        data: JSON.stringify({ value: "true" }),
      }),
      window.CRM.APIRequest({
        method: "POST",
        path: `user/${window.CRM.userId}/setting/finance.show.payments`,
        dataType: "json",
        data: JSON.stringify({ value: "true" }),
      }),
    ])
      .catch(() => {}) // ignore errors
      .then(() => {
        // FY pills hold numeric IDs; payment rows expose the formatted fiscal year.
        const currentFY = window.CRM.currentFY || "";

        dataTableConfig.initComplete = () => {
          const table = $("#pledge-payment-v2-table").DataTable();
          updateYTDBadge(table.rows().data(), currentFY);
          updateGivingSummary(table);
        };

        const pledgeTable = $("#pledge-payment-v2-table").DataTable(dataTableConfig);

        // Re-calculate summary on every draw (filter/sort change)
        pledgeTable.on("draw", () => {
          updateGivingSummary(pledgeTable);
        });

        // Set the active FY pill based on the initial fyid
        $(".pledge-fy-pill").removeClass("active");
        $(`.pledge-fy-pill[data-fy='${initialFyid || 0}']`).addClass("active");
        if (!$(".pledge-fy-pill.active").length) {
          // If no pill matched (e.g. initialFyid not in list), default to first pill
          $(".pledge-fy-pill").first().addClass("active");
        }

        // Type filter pills: client-side column 0 (Type) search — unchanged
        $(".pledge-type-pill").on("click", function (e) {
          e.preventDefault();
          $(".pledge-type-pill").removeClass("active");
          $(this).addClass("active");
          pledgeTable
            .column(0)
            .search($(this).data("filter") || "")
            .draw();
        });

        // Fiscal year filter pills: server-side reload via fyid param
        $(".pledge-fy-pill").on("click", function (e) {
          e.preventDefault();
          $(".pledge-fy-pill").removeClass("active");
          $(this).addClass("active");
          const fy = parseInt($(this).data("fy") || "0", 10) || 0;
          // Persist selection in URL without page reload. All Time is written
          // as an explicit fyid=0 (not by deleting the param) so a refresh or
          // shared/bookmarked URL can tell "All Time was chosen" apart from
          // "no selection yet, use the current-FY default" — see initialFyid
          // parsing above.
          const params = new URLSearchParams(window.location.search);
          params.set("fyid", fy);
          window.history.replaceState(
            {},
            "",
            window.location.pathname + (params.toString() ? `?${params.toString()}` : ""),
          );
          // Reload DataTable with the new server-side fyid
          pledgeTable.ajax.url(getPledgeAjaxUrl(fy)).load();
        });
      });

    // Handle pledge/payment deletion via API
    $(document).on("click", ".pledge-delete-btn", function () {
      const groupKey = $(this).data("group-key");
      window.CRM.confirmAction(
        i18next.t("Delete"),
        i18next.t("Are you sure you want to permanently delete this pledge record?"),
        () => {
          fetch(`${window.CRM.root}/api/payments/${encodeURIComponent(groupKey)}`, {
            method: "DELETE",
          })
            .then(async (res) => {
              if (res.ok) {
                window.CRM.notify(i18next.t("Deleted successfully"), { type: "success" });
                setTimeout(() => window.location.reload(), 800);
              } else {
                const data = await res.json().catch(() => ({}));
                const msg = data?.error || data?.message || i18next.t("Delete failed");
                window.CRM.notify(window.CRM.escapeHtml(msg), { type: "danger" });
              }
            })
            .catch(() => {
              window.CRM.notify(i18next.t("Network error, please try again"), { type: "danger" });
            });
        },
      );
    });
  }
}
