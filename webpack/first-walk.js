/**
 * The welcome tour card, in the staff pages and the Member Portal, and the
 * "show the tour again" button on a profile.
 */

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
  panel.classList.add("d-none");
  return save(panel, value).then(
    () => panel.remove(),
    (error) => {
      panel.classList.remove("d-none");
      reportFailure(panel);
      throw error;
    },
  );
}

document.addEventListener("click", (event) => {
  const restart = event.target.closest(".js-first-walk-restart");
  if (restart) {
    save(restart.closest("[data-save-url]"), "0").then(
      () => window.location.assign(restart.dataset.next),
      () => reportFailure(restart.closest("[data-save-url]")),
    );
    return;
  }

  const panel = event.target.closest("#firstWalk");
  if (!panel) return;

  const endButton = event.target.closest("[data-first-walk-end]");
  const exit = event.target.closest("[data-first-walk-exit]");
  if (event.target.closest("[data-first-walk-next]")) {
    const step = Number(panel.dataset.step) + 1;
    showStep(panel, step);
    save(panel, String(step)).catch(() => reportFailure(panel));
  } else if (endButton) {
    end(panel, endButton.dataset.firstWalkEnd).catch(() => {});
  } else if (exit) {
    event.preventDefault();
    end(panel, "finished").then(
      () => window.location.assign(exit.href),
      () => {},
    );
  }
});
