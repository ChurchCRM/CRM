/**
 * The welcome tour: a slide-in panel for staff (opened from the Help menu, and
 * once per browser session while the tour runs), a card in the Member Portal,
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
  el.addEventListener("hidden.bs.offcanvas", () => sessionStorage.setItem(CLOSED_KEY, "1"));
  if (!sessionStorage.getItem(CLOSED_KEY)) panelInstance().show();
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
  panel.querySelector("[data-first-walk-next]").classList.toggle("d-none", last);
  panel.querySelector('[data-first-walk-end="finished"]').classList.toggle("d-none", !last);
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

  if (event.target.closest("[data-first-walk-show]")) sessionStorage.setItem(CLOSED_KEY, "1");

  const endButton = event.target.closest("[data-first-walk-end]");
  if (event.target.closest("[data-first-walk-next]")) {
    const step = Number(panel.dataset.step) + 1;
    showStep(panel, step);
    save(panel, String(step)).catch(() => reportFailure(panel));
  } else if (endButton) {
    end(panel, endButton.dataset.firstWalkEnd).catch(() => {});
  }
});

document.addEventListener("DOMContentLoaded", autoOpen);
