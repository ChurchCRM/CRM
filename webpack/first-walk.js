/**
 * The welcome tour: a card docked at the bottom left for staff (collapsible, reopened
 * from the Help menu), a card in the Member Portal, and the "show the tour again"
 * button on a profile. Next and Back open the step's page.
 */

const COLLAPSED_KEY = "firstWalkCollapsed";

function dockedPanel() {
  const el = document.getElementById("firstWalk");
  return el?.hasAttribute("data-first-walk-dock") ? el : null;
}

function setCollapsed(panel, collapsed) {
  panel.classList.toggle("first-walk-collapsed", collapsed);
  panel.querySelector("[data-first-walk-toggle]").setAttribute("aria-expanded", String(!collapsed));
  if (collapsed) sessionStorage.setItem(COLLAPSED_KEY, "1");
  else sessionStorage.removeItem(COLLAPSED_KEY);
}

// Outline the sidebar entry the current step is about.
function markMenu(panel) {
  document.querySelectorAll(".first-walk-target").forEach((el) => el.classList.remove("first-walk-target"));
  const url = panel.querySelector(`[data-first-walk-step="${panel.dataset.step}"]`)?.dataset.url;
  if (!url) return;
  const path = new URL(url, window.location.href).pathname;
  const link = [...document.querySelectorAll('#sidebar-menu a[href]:not([href^="#"])')].find(
    (a) => new URL(a.href).pathname === path,
  );
  link?.closest("#sidebar-menu > .navbar-nav > .nav-item")?.classList.add("first-walk-target");
}

function init() {
  const panel = dockedPanel();
  if (!panel) return;
  setCollapsed(panel, sessionStorage.getItem(COLLAPSED_KEY) === "1");
  markMenu(panel);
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
  const count = panel.querySelector("[data-first-walk-count]");
  if (count) count.textContent = `${step + 1}/${steps.length}`;
  panel.querySelector("[data-first-walk-bar]").style.width = `${Math.round(((step + 1) / steps.length) * 100)}%`;
  if (dockedPanel()) markMenu(panel);
}

function end(panel, value) {
  panel.hidden = true;
  return save(panel, value).then(
    () => {
      panel.remove();
      document.querySelectorAll(".first-walk-target").forEach((el) => el.classList.remove("first-walk-target"));
    },
    (error) => {
      panel.hidden = false;
      reportFailure(panel);
      throw error;
    },
  );
}

document.addEventListener("click", (event) => {
  const restart = event.target.closest(".js-first-walk-restart");
  if (restart) {
    event.preventDefault();
    const docked = dockedPanel();
    if (restart.hasAttribute("data-first-walk-open") && docked) {
      setCollapsed(docked, false);
      return;
    }
    sessionStorage.removeItem(COLLAPSED_KEY);
    save(restart.closest("[data-save-url]"), "0").then(
      () => window.location.assign(restart.dataset.next),
      () => reportFailure(restart.closest("[data-save-url]")),
    );
    return;
  }

  const panel = event.target.closest("#firstWalk");
  if (!panel) return;

  if (event.target.closest("[data-first-walk-toggle]")) {
    setCollapsed(panel, !panel.classList.contains("first-walk-collapsed"));
    return;
  }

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
        if (url && new URL(url, window.location.href).origin === window.location.origin) window.location.assign(url);
      },
      () => reportFailure(panel),
    );
  } else if (endButton) {
    end(panel, endButton.dataset.firstWalkEnd).catch(() => {});
  }
});

document.addEventListener("DOMContentLoaded", init);
