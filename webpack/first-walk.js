/**
 * The welcome tour: a slide-in panel for staff (open on every page while the tour
 * runs until it is closed, and reopened from the Help menu), a card in the Member Portal,
 * and the "show the tour again" button on a profile.
 */

const CLOSED_KEY = "firstWalkClosed";

function panelInstance() {
  const el = document.getElementById("firstWalk");
  return el?.classList.contains("offcanvas") ? window.bootstrap.Offcanvas.getOrCreateInstance(el) : null;
}

function openPanel() {
  sessionStorage.removeItem(CLOSED_KEY);
  panelInstance()?.show();
}

function autoOpen() {
  const el = document.getElementById("firstWalk");
  if (!el?.classList.contains("offcanvas")) return;
  const peek = document.getElementById("firstWalkPeek");
  el.addEventListener("show.bs.offcanvas", () => peek.classList.add("d-none"));
  el.addEventListener("hidden.bs.offcanvas", () => {
    sessionStorage.setItem(CLOSED_KEY, "1");
    if (el.isConnected) peek.classList.remove("d-none");
  });
  if (sessionStorage.getItem(CLOSED_KEY)) peek.classList.remove("d-none");
  else panelInstance().show();
}

let saving = Promise.resolve();

// Saves run one after another, so a quick Next, Next cannot arrive out of order.
function save(source, value) {
  const headers = { "Content-Type": "application/json" };
  const token = source.querySelector('input[name="csrf_token"]')?.value;
  if (token) headers["X-CSRF-Token"] = token;
  const request = saving
    .catch(() => {})
    .then(() =>
      fetch(source.dataset.saveUrl, { method: "POST", headers, body: JSON.stringify({ value }), keepalive: true }),
    )
    .then((response) => {
      if (!response.ok) throw new Error(String(response.status));
    });
  saving = request;
  return request;
}

function reportFailure(source) {
  const message = source.dataset.errorMessage;
  if (window.CRM.portalToast) {
    window.CRM.portalToast(message, "danger");
  } else {
    window.CRM.notify(message, { type: "danger" });
  }
}

function showStep(panel, step) {
  const steps = panel.querySelectorAll("[data-first-walk-step]");
  panel.dataset.step = String(step);
  steps.forEach((el, index) => {
    el.classList.toggle("d-none", index !== step);
  });
  const last = step === steps.length - 1;
  panel.querySelector("[data-first-walk-back]").classList.toggle("d-none", step === 0);
  panel.querySelector("[data-first-walk-next]").classList.toggle("d-none", last);
  panel.querySelector('[data-first-walk-end="finished"]').classList.toggle("d-none", !last);
  const count = document.querySelector("[data-first-walk-count]");
  if (count) count.textContent = `${step + 1}/${steps.length}`;
  panel.querySelector("[data-first-walk-bar]").style.width = `${Math.round(((step + 1) / steps.length) * 100)}%`;
}

function end(panel, value) {
  const slideIn = panelInstance();
  if (slideIn) slideIn.hide();
  else panel.classList.add("d-none");
  return save(panel, value).then(
    () => {
      if (slideIn && panel.classList.contains("show")) {
        panel.addEventListener("hidden.bs.offcanvas", () => panel.remove(), { once: true });
      } else {
        panel.remove();
      }
      document.getElementById("firstWalkPeek")?.remove();
    },
    (error) => {
      if (slideIn) slideIn.show();
      else panel.classList.remove("d-none");
      reportFailure(panel);
      throw error;
    },
  );
}

document.addEventListener("click", (event) => {
  const restart = event.target.closest(".js-first-walk-restart");
  if (restart) {
    event.preventDefault();
    if (restart.hasAttribute("data-first-walk-open") && panelInstance()) {
      openPanel();
      return;
    }
    sessionStorage.removeItem(CLOSED_KEY);
    save(restart.closest("[data-save-url]"), "0").then(
      () => window.location.assign(restart.dataset.next),
      () => reportFailure(restart.closest("[data-save-url]")),
    );
    return;
  }

  const panel = event.target.closest("#firstWalk");
  if (!panel) return;

  const endButton = event.target.closest("[data-first-walk-end]");
  const move = event.target.closest("[data-first-walk-next]")
    ? 1
    : event.target.closest("[data-first-walk-back]")
      ? -1
      : 0;
  if (move) {
    const step = Number(panel.dataset.step) + move;
    showStep(panel, step);
    const url = panel.querySelector(`[data-first-walk-step="${step}"]`).dataset.url;
    save(panel, String(step)).then(
      () => {
        if (!url) return;
        // The step's page opens with the panel tucked away, behind the Quick tour tab.
        sessionStorage.setItem(CLOSED_KEY, "1");
        window.location.assign(url);
      },
      () => reportFailure(panel),
    );
  } else if (endButton) {
    end(panel, endButton.dataset.firstWalkEnd).catch(() => {});
  }
});

document.addEventListener("DOMContentLoaded", autoOpen);
