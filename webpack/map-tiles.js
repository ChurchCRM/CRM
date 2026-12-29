import L from "./leaflet-global";

/**
 * Add the configured tile server to a map, with the attribution and report
 * link OpenStreetMap asks for.
 */
export function addTileLayer(map) {
  const t = (key) => window.i18next?.t(key) ?? key;
  L.tileLayer(window.CRM.mapTileUrl, {
    maxZoom: 19,
    attribution:
      '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' +
      ` | <a href="https://www.openstreetmap.org/fixthemap" target="_blank" rel="noopener">${t("Report a map issue")}</a>`,
  }).addTo(map);
}
