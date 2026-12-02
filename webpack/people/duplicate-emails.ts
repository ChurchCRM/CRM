/**
 * People Reports → Duplicate Emails. Admins get a shortcut to Merge Duplicate People
 * with two of the people sharing the address already picked.
 * A merge takes two records, so a larger group ticks which two.
 */
import { escapeAttribute, escapeHtml } from "../utils/escape-html";

type Sharer = { id: number; name: string; familyId: number | null; familyName: string | null };

function link(path: string, text: string, className: string): string {
  return `<a class="${className}" href="${escapeAttribute(`${window.CRM?.root}${path}`)}">${escapeHtml(text)}</a>`;
}

function peopleList(people: Sharer[], pickTwo: boolean): string {
  const items = people.map(({ id, name, familyId, familyName }) => {
    const family =
      familyId === null
        ? ""
        : ` <span class="text-secondary">· ${link(`/people/family/${familyId}`, familyName ?? "", "text-reset")}</span>`;
    const pick = pickTwo
      ? `<input type="checkbox" class="form-check-input me-2 merge-pick" value="${id}" aria-label="${escapeAttribute(name)}">`
      : "";
    return `<li class="py-1">${pick}${link(`/people/view/${id}`, name, "fw-bold")} <span class="text-secondary small">#${id}</span>${family}</li>`;
  });
  return `<ul class="list-unstyled mb-0">${items.join("")}</ul>`;
}

function mergeUrl(winner: number, duplicate: number): string {
  return `${window.CRM?.root}/admin/people/merge?winner=${winner}&duplicate=${duplicate}`;
}

function mergeAction(people: Sharer[]): string {
  const label = `<i class="fa-solid fa-code-merge me-1"></i>${escapeHtml(i18next.t("Merge Records"))}`;
  const className = "btn btn-sm btn-outline-primary text-nowrap merge-people";
  if (people.length === 2) {
    return `<a class="${className}" href="${escapeAttribute(mergeUrl(people[0].id, people[1].id))}">${label}</a>`;
  }
  return `<button type="button" class="${className}" disabled>${label}</button><div class="small text-secondary mt-1">${escapeHtml(i18next.t("Select two people to merge"))}</div>`;
}

/** At most two ticks per address; the merge button wakes up on the second. */
function onPick(box: HTMLInputElement): void {
  const row = box.closest("tr");
  const button = row?.querySelector<HTMLButtonElement>("button.merge-people");
  if (!row || !button) {
    return;
  }
  const boxes = [...row.querySelectorAll<HTMLInputElement>(".merge-pick")];
  const picked = boxes.filter((b) => b.checked);
  for (const b of boxes) {
    b.disabled = picked.length === 2 && !b.checked;
  }
  button.disabled = picked.length !== 2;
  button.onclick = () => window.location.assign(mergeUrl(Number(picked[0].value), Number(picked[1].value)));
}

function init(): void {
  const table = document.getElementById("dupEmails");
  if (!table) {
    return;
  }
  const canMerge = table.dataset.canMerge === "1";
  const columns: object[] = [
    { title: i18next.t("Email"), data: "email", render: (email: string) => escapeHtml(email) },
    {
      title: i18next.t("People"),
      data: "people",
      // Search and sort on names, not on the markup around them.
      render: (people: Sharer[], type: string) =>
        type === "display"
          ? peopleList(people, canMerge && people.length > 2)
          : people.map(({ name, familyName }) => `${name} ${familyName ?? ""}`).join(" "),
    },
  ];
  if (canMerge) {
    columns.push({
      title: "",
      data: "people",
      orderable: false,
      searchable: false,
      className: "text-end",
      render: mergeAction,
    });
    table.addEventListener("change", ({ target }) => {
      if (target instanceof HTMLInputElement && target.classList.contains("merge-pick")) {
        onPick(target);
      }
    });
  }
  $(table).DataTable({
    ajax: { url: `${window.CRM?.root}/api/persons/duplicate/emails`, dataSrc: "emails" },
    autoWidth: false,
    columns,
    ...window.CRM?.plugin?.dataTable,
  });
}

$(() => window.CRM?.onLocalesReady?.(init));
