/**
 * The one jQuery-based API request helper. `window.CRM.APIRequest` and
 * `window.CRM.AdminAPIRequest` are this function with a fixed URL prefix.
 * Returns the jqXHR so callers can chain `.done()` / `.fail()`.
 */

type ApiRequestOptions = JQuery.AjaxSettings & {
  path: string;
  suppressErrorDialog?: boolean;
};

export function apiRequest(prefix: string, options: ApiRequestOptions): JQuery.jqXHR | Promise<never> {
  const $ = (window as unknown as { jQuery?: JQueryStatic }).jQuery;
  const crm = window.CRM as unknown as { root: string; system: { handlejQAJAXError: (...args: unknown[]) => void } };
  if (!$ || typeof $.ajax !== "function") {
    console.error("[CRM.apiRequest] jQuery.ajax not available");
    return Promise.reject(new Error("jQuery not available - cannot make API request"));
  }

  const { path, suppressErrorDialog, ...rest } = options;
  const callerBeforeSend = rest.beforeSend;
  const hasBody = rest.data !== undefined && rest.data !== null;

  const settings: JQuery.AjaxSettings = {
    ...rest,
    method: rest.method ?? "GET",
    dataType: "json",
    url: `${crm.root}${prefix}${path}`,
    beforeSend(jqXHR, ajaxSettings) {
      (jqXHR as JQuery.jqXHR & { url?: string }).url = ajaxSettings.url;
      return callerBeforeSend?.call(this, jqXHR, ajaxSettings as JQuery.AjaxSettings & { path: string });
    },
  };
  if (hasBody) {
    settings.contentType = "application/json";
  }
  if (typeof settings.error !== "function") {
    settings.error = (jqXHR, textStatus, errorThrown) => {
      crm.system.handlejQAJAXError(jqXHR, textStatus, errorThrown, suppressErrorDialog);
    };
  }
  return $.ajax(settings);
}

export const apiRequestV1 = (options: ApiRequestOptions) => apiRequest("/api/", options);
export const adminApiRequest = (options: ApiRequestOptions) => apiRequest("/admin/api/", options);
