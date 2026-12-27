/**
 * People Dashboard — webpack entry
 * Initializes dashboard tables and age distribution chart
 */

import ApexCharts from "apexcharts";
import { initializeMainDashboard } from "../src/skin/js/MainDashboard";

document.addEventListener("DOMContentLoaded", () => {
  const ageChartElement = document.getElementById("age-stats-bar");
  if (ageChartElement) {
    new ApexCharts(ageChartElement, {
      chart: { type: "bar", height: 300, toolbar: { show: false } },
      plotOptions: { bar: { borderRadius: 3, columnWidth: "60%" } },
      series: [{ name: ageChartElement.dataset.seriesName, data: JSON.parse(ageChartElement.dataset.values) }],
      xaxis: { categories: JSON.parse(ageChartElement.dataset.labels), labels: { rotate: -45 } },
      yaxis: { title: { text: ageChartElement.dataset.axisTitle }, forceNiceScale: true },
      dataLabels: { enabled: false },
      grid: { borderColor: "#f0f0f0" },
    }).render();
  }

  // Initialize dashboard components when locales are ready
  if (window.CRM?.onLocalesReady) {
    window.CRM.onLocalesReady(initializeMainDashboard);
  }

  // Photo viewer click handlers are registered globally in avatar-loader.ts
});
