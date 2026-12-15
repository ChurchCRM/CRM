import { fetchAdminAPI } from "./api-utils";
import { notifyError } from "./common/notify";

document.addEventListener("change", async (event) => {
  const toggle = event.target;
  if (toggle.id !== "telemetry-page-usage") return;

  const checked = toggle.checked;
  toggle.disabled = true;
  try {
    await fetchAdminAPI("system/telemetry-consent", {
      method: "POST",
      body: JSON.stringify({ level: checked ? "full" : "default" }),
    });
    window.location.reload();
  } catch {
    toggle.checked = !checked;
    toggle.disabled = false;
    notifyError(window.i18next.t("Failed to save settings"));
  }
});

document.addEventListener("click", (event) => {
  const button = event.target.closest(".copy-btn");
  if (button) window.CRM.copyToClipboard(button.dataset.copy);
});

// Tab panes are hidden until their tab is shown, so a deep link has to show it.
function showTabFromHash() {
  const pane = document.getElementById(window.location.hash.slice(1));
  if (!pane?.classList.contains("tab-pane")) return;
  window.bootstrap.Tab.getOrCreateInstance(document.querySelector(`[data-bs-toggle="tab"][href="#${pane.id}"]`)).show();
  pane.closest(".card").scrollIntoView();
}

function setWarning(element, from, to) {
  element?.classList.remove(...from.split(" "));
  element?.classList.add(...to.split(" "));
}

function icon(name) {
  const element = document.createElement("i");
  element.className = `fa ${name} me-1`;
  return element;
}

function compareTimezones() {
  const { serverTimezone, configuredTimezone, text } = window.CRM.debugPage;
  const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || text.unknown;
  const now = new Date();
  const pad = (value) => String(value).padStart(2, "0");
  const offset = -now.getTimezoneOffset();
  const utcOffset = `UTC${offset >= 0 ? "+" : "-"}${pad(Math.floor(Math.abs(offset) / 60))}:${pad(Math.abs(offset) % 60)}`;
  const date = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
  const time = `${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;

  document.getElementById("browser-timezone").textContent = browserTimezone;
  document.getElementById("browser-time").textContent = `${date} ${time} (${utcOffset})`;

  const browserMatches = browserTimezone === (configuredTimezone || serverTimezone);
  const badge = document.getElementById("browser-tz-badge");
  badge.classList.add(...(browserMatches ? ["bg-success-lt", "text-success"] : ["bg-warning-lt", "text-warning"]));
  badge.replaceChildren(...(browserMatches ? [icon("fa-check")] : [icon("fa-triangle-exclamation"), text.mismatch]));

  const summary = document.getElementById("timezone-summary");
  const issues = Number(Boolean(configuredTimezone) && configuredTimezone !== serverTimezone) + Number(!browserMatches);
  const line = document.createElement("span");
  line.className = issues ? "text-warning" : "text-success";
  line.append(
    icon(issues ? "fa-triangle-exclamation" : "fa-circle-check"),
    issues ? `${issues} ${issues === 1 ? text.mismatchOne : text.mismatchMany}` : text.allMatch,
  );
  summary.replaceChildren(line);

  if (browserMatches) return;
  const hint = document.createElement("small");
  hint.className = "text-body-secondary d-block";
  hint.textContent = text.browserDiffers;
  summary.append(hint);

  // The server cannot see the browser timezone, so the page state is raised here.
  setWarning(document.querySelector("#debug-timezone .card-status-top"), "bg-success", "bg-warning");
  const chip = document.querySelector('.debug-status-chip[href="#debug-timezone"]');
  setWarning(chip, "bg-success-lt text-success", "bg-warning-lt text-warning");
  setWarning(chip?.querySelector("i"), "fa-check", "fa-triangle-exclamation");
  setWarning(document.getElementById("debug-status-banner"), "border-success", "border-warning");
  document
    .getElementById("debug-status-banner-headline")
    .replaceChildren(icon("fa-triangle-exclamation text-warning"), text.issuesDetected);
}

window.addEventListener("hashchange", showTabFromHash);
window.CRM.onLocalesReady(() => {
  compareTimezones();
  showTabFromHash();
});
