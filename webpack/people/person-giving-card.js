/**
 * Giving card on the person view (Finance role only): what is credited to the
 * person this fiscal year, the household's total beside it, and the D11 offer
 * to move this year's gifts from a family the person has left.
 */
import { confirmAction } from "../common/confirm-action";
import { escapeHtml } from "../utils/escape-html";

const yearToDate = (rows) =>
  rows
    .filter((row) => row.PledgeOrPayment === "Payment" && row.FormattedFY === window.CRM.currentFY)
    .reduce((sum, row) => sum + (parseFloat(row.Amount) || 0), 0);

const lastPayment = (rows) =>
  rows
    .filter((row) => row.PledgeOrPayment === "Payment")
    .reduce((last, row) => (!last || row.Date > last.Date ? row : last), null);

function renderFamilyChange(card, personId) {
  const box = card.querySelector("#person-family-change");
  box.replaceChildren();
  window.CRM.APIRequest({ path: `payments/person/${personId}/family-change` }).then((resp) => {
    if (!resp.currentFamily) {
      return;
    }
    resp.oldFamilies.forEach((old) => {
      const alert = document.createElement("div");
      alert.className = "alert alert-info mb-2";
      alert.dataset.cy = "family-change";
      const text = document.createElement("div");
      text.textContent = i18next.t("Gifts and pledges from this year are still with the {{family}} family: {{total}}", {
        family: old.name,
        total: old.rows,
        interpolation: { escapeValue: false },
      });
      const button = document.createElement("button");
      button.type = "button";
      button.className = "btn btn-sm btn-primary mt-2";
      button.textContent = i18next.t("Move them to {{family}}", {
        family: resp.currentFamily.name,
        interpolation: { escapeValue: false },
      });
      button.addEventListener("click", () => {
        confirmAction(
          i18next.t("Move gifts"),
          escapeHtml(
            i18next.t(
              "Move this person's gifts and pledges for this year from the {{from}} family to the {{to}} family?",
              {
                from: old.name,
                to: resp.currentFamily.name,
                interpolation: { escapeValue: false },
              },
            ),
          ),
          () => {
            button.disabled = true;
            window.CRM.APIRequest({
              path: `payments/person/${personId}/family-change`,
              method: "POST",
              headers: { "X-CSRF-Token": card.dataset.csrfToken },
              data: JSON.stringify({ fromFamilyId: old.familyId, toFamilyId: resp.currentFamily.familyId }),
            }).then(
              () => {
                window.CRM.notify(i18next.t("Gifts moved"), { type: "success" });
                loadCard(card);
              },
              () => loadCard(card),
            );
          },
          { tone: "primary", confirmLabel: i18next.t("Move") },
        );
      });
      alert.append(text, button);
      box.append(alert);
    });
  });
}

function renderPledges(card, personId) {
  window.CRM.APIRequest({ path: `payments/person/${personId}/pledges` }).then((resp) => {
    const lines = resp?.pledges ?? [];
    const list = card.querySelector("#person-pledge-list");
    list.replaceChildren();
    for (const line of lines) {
      const item = document.createElement("li");
      item.className = "mb-1";
      item.dataset.cy = "person-pledge";
      const link = document.createElement("a");
      link.href = `${window.CRM.root}/finance/pledge/${encodeURIComponent(line.groupKey)}`;
      link.textContent = line.fund;
      const progress = document.createElement("span");
      progress.className = "text-body-secondary";
      progress.textContent = ` — ${i18next.t("{{given}} of {{pledged}} given", {
        given: window.CRM.currency.format(line.given),
        pledged: window.CRM.currency.format(line.pledged),
        interpolation: { escapeValue: false },
      })}`;
      item.append(link, progress);
      list.append(item);
    }
    card.querySelector("#person-pledges").classList.toggle("d-none", lines.length === 0);
  });
}

function loadCard(card) {
  const personId = card.dataset.personId;
  const familyId = Number(card.dataset.familyId);
  const listOf = (path) => window.CRM.APIRequest({ path }).then((resp) => resp?.data ?? []);

  Promise.all([
    listOf(`payments/person/${personId}/list?fyid=0`),
    familyId > 0 ? listOf(`payments/family/${familyId}/list?fyid=0`) : [],
  ])
    .then(([personRows, familyRows]) => {
      card.querySelector("#giving-history-loading").classList.add("d-none");
      if (personRows.length === 0 && familyRows.length === 0) {
        card.querySelector("#giving-history-empty").classList.remove("d-none");
        return;
      }
      const ytd = yearToDate(personRows);
      card.querySelector("#person-giving-ytd").textContent = window.CRM.currency.format(ytd);
      const household = card.querySelector("#household-giving-ytd");
      if (household) {
        household.textContent = window.CRM.currency.format(yearToDate(familyRows));
      }
      const badge = card.querySelector("#person-ytd-total-badge");
      badge.textContent = `${i18next.t("YTD")} ${window.CRM.currency.format(ytd)}`;
      badge.classList.toggle("d-none", ytd <= 0);

      const last = lastPayment(personRows);
      card.querySelector("#person-last-gift-row").classList.toggle("d-none", !last);
      if (last) {
        const amount = window.CRM.currency.format(parseFloat(last.Amount) || 0);
        card.querySelector("#person-last-gift").textContent = last.Fund
          ? `${amount} (${last.Fund}) — ${last.Date}`
          : `${amount} — ${last.Date}`;
      }
      card.querySelector("#giving-history-content").classList.remove("d-none");
    })
    .catch(() => {
      card.querySelector("#giving-history-loading").classList.add("d-none");
      card.querySelector("#giving-history-empty").classList.remove("d-none");
    });

  renderFamilyChange(card, personId);
  renderPledges(card, personId);
}

export function initPersonGivingCard() {
  const card = document.getElementById("giving-history-card");
  if (card) {
    loadCard(card);
  }
}
