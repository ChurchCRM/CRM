import L from "leaflet";
import markerIcon from "leaflet/dist/images/marker-icon.png";
import markerIcon2x from "leaflet/dist/images/marker-icon-2x.png";
import markerShadow from "leaflet/dist/images/marker-shadow.png";

delete L.Icon.Default.prototype._getIconUrl;
L.Icon.Default.mergeOptions({
  iconUrl: markerIcon,
  iconRetinaUrl: markerIcon2x,
  shadowUrl: markerShadow,
});

// OpenStreetMap blocks tile requests without a Referer; override a stricter server Referrer-Policy.
L.TileLayer.mergeOptions({ referrerPolicy: "strict-origin-when-cross-origin" });

window.L = L;

export default L;
