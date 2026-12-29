/** Browser exceptions send at Default and Full; page views are handled server-side. */

import posthog from "posthog-js";

const cfg = window.CRM?.telemetry;
// Chrome reports this when a ResizeObserver callback changes layout before
// every notification in the frame is delivered. FullCalendar's own observer
// does that; it is not an application exception.
function isBenignResizeObserverLoop(event) {
  if (event?.event !== "$exception") {
    return false;
  }
  const list = event.properties?.$exception_list || [];
  return list.some((item) => {
    const text = `${item?.value || ""} ${item?.type || ""}`;
    return text.includes("ResizeObserver loop");
  });
}

function stripUrlDetails(value) {
  if (typeof value !== "string") {
    return value;
  }

  try {
    const url = new URL(value, window.location.origin);
    const rootPath = (window.CRM?.root || "").replace(/\/+$/, "");
    if (rootPath && (url.pathname === rootPath || url.pathname.startsWith(`${rootPath}/`))) {
      url.pathname = url.pathname.slice(rootPath.length) || "/";
    }
    return url.pathname;
  } catch {
    return value.split(/[?#]/, 1)[0];
  }
}

// Stack frames and messages carry this installation's address; replace it wherever it appears.
function scrubHost(value, replacements) {
  if (typeof value === "string") {
    return replacements
      .reduce((text, [needle, replacement]) => text.split(needle).join(replacement), value)
      .replace(/\/(?:\d|%3\d)+(?=\/|[?#\s):]|$)/gi, "/{id}");
  }
  if (Array.isArray(value)) {
    return value.map((item) => scrubHost(item, replacements));
  }
  if (value && typeof value === "object") {
    for (const key of Object.keys(value)) {
      value[key] = scrubHost(value[key], replacements);
    }
  }
  return value;
}

// The browser's own errors name code; any other error's text can quote what is on the page.
const ENGINE_ERRORS = new Set(["TypeError", "ReferenceError", "RangeError"]);

function sanitizeException(item) {
  const value = ENGINE_ERRORS.has(item?.type)
    ? String(item.value ?? "")
        .replace(/(operator to search for '[^']*' in|on (?:string|number|boolean)) .*$/s, "$1 [value]")
        .replace(/(["'])(.*?)\1/gs, (quoted, _mark, text) => (/^[\w$.#-]+$/.test(text) ? quoted : "[value]"))
        .replace(/^"[^"]*"/, "[value]")
    : "[redacted]";
  for (const frame of item?.stacktrace?.frames || []) {
    if (typeof frame.filename === "string") {
      frame.filename = frame.filename.split(/[?#]/, 1)[0];
    }
  }
  return { ...item, value };
}

// A path segment that is a number, a long token or encoded text can identify a record.
function maskPath(path) {
  return path
    .split("/")
    .map((part) => (/^\d+$|[%@\s]|^(?=.*\d)[\w-]{16,}$/.test(part) ? "{id}" : part))
    .join("/");
}

const SENT_PROPERTIES = new Set([
  "token",
  "distinct_id",
  "$insert_id",
  "$time",
  "$lib",
  "$lib_version",
  "$browser",
  "$browser_version",
  "$os",
  "$os_version",
  "$device_type",
  "$current_url",
  "$pathname",
  "$exception_list",
  "$exception_level",
  "$process_person_profile",
  "crm_version",
  "install_profile",
  "install_path_type",
  ...Object.keys(cfg?.properties || {}),
]);

function sanitizeEvent(event) {
  if (event?.event !== "$exception" || isBenignResizeObserverLoop(event)) {
    return null;
  }

  const properties = Object.fromEntries(
    Object.entries(event.properties || {}).filter(([property]) => SENT_PROPERTIES.has(property)),
  );
  properties.$geoip_disable = true;
  for (const property of ["$current_url", "$pathname"]) {
    if (typeof properties[property] === "string") {
      properties[property] = maskPath(stripUrlDetails(properties[property]));
    }
  }
  if (Array.isArray(properties.$exception_list)) {
    properties.$exception_list = properties.$exception_list.map(sanitizeException);
  }
  const rootPath = (window.CRM?.root || "").replace(/\/+$/, "");
  const { origin, host, hostname } = window.location;
  const replacements = [
    [`${origin}${rootPath}`, ""],
    [origin, ""],
    [host, "[host]"],
    [hostname, "[host]"],
  ].filter(([needle]) => needle && needle !== "null");
  event.properties = scrubHost(properties, replacements);
  delete event.$set;
  delete event.$set_once;

  return event;
}

if (cfg?.key && cfg.distinctID && cfg.install_profile !== "test") {
  posthog.init(cfg.key, {
    api_host: cfg.endpoint,
    capture_pageview: false,
    capture_performance: { web_vitals: false, network_timing: false },
    autocapture: false,
    capture_heatmaps: false,
    disable_session_recording: true,
    capture_exceptions: true,
    person_profiles: "never",
    ip: false,
    bootstrap: { distinctID: cfg.distinctID },
    // Nothing is kept in the browser, so an ID from before a restore can never come back.
    persistence: "memory",
    before_send: sanitizeEvent,
  });
  const superProperties = {
    ...cfg.properties,
    install_profile: cfg.install_profile,
    install_path_type: window.CRM?.root && window.CRM.root !== "/" ? "subdirectory" : "root",
  };
  if (window.CRM?.version) {
    superProperties.crm_version = window.CRM.version;
  }
  posthog.register(superProperties);
}
