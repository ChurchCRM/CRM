import ApexCharts from "apexcharts";

const initDepositChart = (range) => {
  const container = document.getElementById("deposit-lineGraph");
  if (!container) return;
  const $ = window.$;
  let requestId = 0;
  let chart = null;
  const cssVar = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

  const load = () => {
    const current = ++requestId;
    if (chart) {
      chart.destroy();
      chart = null;
    }
    $("#depositChartRow .card-body").html('<div id="deposit-lineGraph" class="deposit-line-graph"></div>');

    window.CRM.APIRequest({
      method: "GET",
      path:
        range.from || range.to
          ? `deposits/dashboard-by-fund?from=${range.from ?? ""}&to=${range.to ?? ""}`
          : "deposits/dashboard-by-fund?all=1",
    }).done((data) => {
      if (current !== requestId) return;
      if (!data || !data.funds || data.funds.length === 0) {
        $("#depositChartRow .card-body").html(
          '<div class="empty py-4"><div class="empty-icon"><i class="fa-solid fa-circle-dollar-to-slot fa-2x text-muted"></i></div>' +
            '<p class="empty-title">' +
            i18next.t("No Deposits") +
            "</p>" +
            '<p class="empty-subtitle text-muted">' +
            i18next.t("No deposit data available yet") +
            "</p></div>",
        );
        return;
      }
      chart = new ApexCharts(document.getElementById("deposit-lineGraph"), {
        chart: { type: "line", height: 250, toolbar: { show: true } },
        series: data.funds.map((fund) => ({ name: fund.name, data: fund.data })),
        xaxis: { categories: data.dates.map((date) => window.moment(date).format("MM-DD-YY")) },
        yaxis: { title: { text: i18next.t("Amount") } },
        legend: { show: true },
        stroke: { curve: "smooth", width: 2 },
        grid: { show: true, borderColor: cssVar("--tblr-border-color") },
      });
      chart.render();
    });
  };

  load();
};

document.addEventListener("DOMContentLoaded", () => {
  window.CRM.onLocalesReady(() => {
    const config = window.financeDashboardConfig;
    initDepositChart(config.depositRange);

    const rangeSelect = document.getElementById("finance-range");
    rangeSelect?.addEventListener("change", () => {
      const [kind, value] = rangeSelect.value.split(":");
      const query = kind === "days" ? `?days=${value}` : `?fyid=${kind === "all" ? 0 : value}`;
      const saved = kind === "days" ? rangeSelect.value : kind;
      const go = () => {
        window.location.search = query;
      };
      window.CRM.APIRequest({
        method: "POST",
        path: `user/${window.CRM.userId}/setting/ui.dashboard.finance.range`,
        dataType: "json",
        data: JSON.stringify({ value: saved }),
        suppressErrorDialog: true,
      }).always(go);
    });
    const element = document.getElementById("payments-by-fund-chart");
    if (element && config.funds.length > 0) {
      const chart = new ApexCharts(element, {
        chart: { type: "bar", height: Math.max(220, config.funds.length * 40), toolbar: { show: false } },
        plotOptions: { bar: { horizontal: true, barHeight: "65%", borderRadius: 4 } },
        colors: [getComputedStyle(document.documentElement).getPropertyValue("--tblr-primary").trim()],
        series: [{ name: i18next.t("Amount"), data: config.funds.map((fund) => fund.amount) }],
        xaxis: {
          categories: config.funds.map((fund) => fund.name),
          labels: { formatter: (value) => window.CRM.currency.format(value, 0) },
        },
        dataLabels: { enabled: false },
        tooltip: { y: { formatter: (value) => window.CRM.currency.format(value) } },
        legend: { show: false },
      });
      chart.render();
    }
  });
});
