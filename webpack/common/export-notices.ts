import { escapeAttribute, escapeHtml } from "../utils/escape-html";
import { apiRequestV1 } from "./api-request";

interface ExportNotice {
  id: number;
  status: string;
  title: string;
  download?: string;
  message?: string;
}

interface ExportNotices {
  inProgress?: boolean;
  notices?: ExportNotice[];
}

let timer = 0;
let polling = false;

function schedule(delayMs: number): void {
  window.clearTimeout(timer);
  timer = window.setTimeout(poll, delayMs);
}

function showNotice(notice: ExportNotice): void {
  const title = escapeHtml(notice.title);
  let message: string;
  if (notice.status === "ready" && notice.download) {
    const href = escapeAttribute(`${window.CRM?.root ?? ""}${notice.download}`);
    message =
      `${escapeHtml(i18next.t("Your export is ready."))} ${title} ` +
      `<a class="btn btn-sm btn-light ms-2" href="${href}">${escapeHtml(i18next.t("Download"))}</a>`;
  } else {
    message =
      `${escapeHtml(notice.message || i18next.t("The export could not be created. Try again."))} ${title} ` +
      `<button type="button" class="btn btn-sm btn-light ms-2" data-export-retry="${notice.id}">${escapeHtml(i18next.t("Try Again"))}</button>`;
  }
  window.CRM?.notify?.(message, { type: notice.status === "ready" ? "success" : "danger", delay: 0 });
  apiRequestV1({
    method: "POST",
    path: `exports/${notice.id}/seen`,
    suppressErrorDialog: true,
  });
}

// My Exports lists the same jobs, so a finished one updates its row and the page's message.
async function refreshMyExports(): Promise<void> {
  const card = document.getElementById("my-exports");
  if (!card) {
    return;
  }
  const response = await fetch(window.location.href);
  if (!response.ok) {
    return;
  }
  const fresh = new DOMParser().parseFromString(await response.text(), "text/html").getElementById("my-exports");
  if (!fresh) {
    return;
  }
  for (const row of card.querySelectorAll<HTMLElement>("[data-export-id]")) {
    const next = fresh.querySelector(`[data-export-id="${row.dataset.exportId}"]`);
    const status = (element: Element) =>
      element.querySelector("[data-export-status]")?.getAttribute("data-export-status");
    if (next && status(next) !== status(row)) {
      row.replaceWith(next);
    }
  }
  if (!fresh.querySelector('[role="status"]')) {
    card.querySelector('[role="status"]')?.remove();
  }
}

function poll(): void {
  if (polling || !window.CRM?.userId) {
    return;
  }
  polling = true;
  const request = apiRequestV1({
    method: "GET",
    path: "exports/notices",
    suppressErrorDialog: true,
  });
  if (!("done" in request)) {
    polling = false;
    return;
  }
  request
    .done((data: ExportNotices) => {
      for (const notice of data.notices ?? []) {
        showNotice(notice);
      }
      if (data.notices?.length) {
        refreshMyExports().catch(() => undefined);
      }
      if (data.inProgress) {
        schedule(3000);
      }
    })
    .fail((xhr: JQuery.jqXHR) => {
      const status = xhr?.status ?? 0;
      // A dropped connection or a server error may pass while the export still runs.
      if (status === 0 || status >= 500) {
        schedule(15000);
      }
    })
    .always(() => {
      polling = false;
    });
}

document.addEventListener("click", (event) => {
  const target = event.target;
  if (!(target instanceof Element)) {
    return;
  }
  const starter = target.closest("[data-export-start]");
  if (starter instanceof HTMLAnchorElement) {
    event.preventDefault();
    fetch(starter.href, { headers: { Accept: "application/json" } })
      .then(async (response) => {
        if (!response.ok) {
          window.CRM?.notify?.(escapeHtml(i18next.t("The export could not be created. Try again.")), {
            type: "danger",
            delay: 0,
          });
          return;
        }
        const body = (await response.json()) as { message?: string };
        window.CRM?.notify?.(escapeHtml(body.message || i18next.t("Preparing your export. You can keep working.")), {
          type: "info",
          delay: 4000,
        });
        schedule(3000);
      })
      .catch(() => {
        window.CRM?.notify?.(escapeHtml(i18next.t("The export could not be created. Try again.")), {
          type: "danger",
          delay: 0,
        });
      });
    return;
  }
  const button = target.closest("[data-export-retry]");
  if (!(button instanceof HTMLButtonElement)) {
    return;
  }
  event.preventDefault();
  const id = button.dataset.exportRetry;
  if (!id) {
    return;
  }
  button.disabled = true;
  const request = apiRequestV1({
    method: "POST",
    path: `exports/${id}/retry`,
    suppressErrorDialog: true,
  });
  if (!("done" in request)) {
    return;
  }
  request
    .done(() => {
      window.CRM?.notify?.(escapeHtml(i18next.t("Preparing your export. You can keep working.")), {
        type: "info",
        delay: 4000,
      });
      schedule(3000);
    })
    .fail(() => {
      button.disabled = false;
      window.CRM?.notify?.(escapeHtml(i18next.t("The export could not be created. Try again.")), {
        type: "danger",
        delay: 0,
      });
    });
});

if (window.CRM) {
  // Call after starting an export without leaving the page.
  window.CRM.watchExports = () => schedule(3000);
}

window.CRM?.onLocalesReady?.(() => {
  if (window.CRM?.userId) {
    poll();
  }
});
