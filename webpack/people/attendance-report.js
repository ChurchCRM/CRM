import ApexCharts from "apexcharts";

document.addEventListener("DOMContentLoaded", () => {
  const element = document.getElementById("attendanceChart");
  if (!element) {
    return;
  }

  const weeks = JSON.parse(element.dataset.weeks);
  new ApexCharts(element, {
    chart: { type: "bar", height: 280, toolbar: { show: false } },
    series: [{ name: element.dataset.seriesName, data: weeks.map((week) => week.attendees) }],
    xaxis: {
      categories: weeks.map((week) => week.label),
      tickAmount: Math.min(weeks.length, 12),
      labels: { rotateAlways: false, hideOverlappingLabels: true },
    },
    yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (value) => Math.round(value) } },
    plotOptions: { bar: { borderRadius: 4 } },
    dataLabels: { enabled: false },
  }).render();
});
