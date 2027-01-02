import { apiRequestV1 } from "./api-request";

interface HeaderBadges {
  cart: number[];
  events: { Birthdays: number; Anniversaries: number; Events: number } | null;
  openDeposits: number | null;
  expensesWaiting: number | null;
  activeFundraisers: number | null;
  selfRegister: { count: number };
  communityFeedback: number;
}

const setText = (id: string, value: number): HTMLElement | null => {
  const el = document.getElementById(id);
  if (el) {
    el.textContent = String(value);
  }
  return el;
};

function applyBadges(badges: HeaderBadges): void {
  if (badges.events) {
    setText("BirthdateNumber", badges.events.Birthdays);
    setText("AnniversaryNumber", badges.events.Anniversaries);
    setText("EventsNumber", badges.events.Events);
  }

  if (badges.openDeposits !== null) {
    setText("openDeposits", badges.openDeposits);
  }
  if (badges.expensesWaiting !== null) {
    setText("expensesWaiting", badges.expensesWaiting)?.classList.toggle("d-none", !badges.expensesWaiting);
  }
  if (badges.activeFundraisers !== null) {
    setText("activeFundraisers", badges.activeFundraisers);
  }

  const pending = badges.selfRegister.count;
  setText("selfRegisterPending", pending)?.classList.toggle("d-none", !pending);
  setText("selfRegisterDashboardCount", pending);

  // The feedback page renders its own list.
  if (!document.getElementById("communityFeedbackList")) {
    setText("communityFeedbackCount", badges.communityFeedback)?.classList.toggle(
      "d-none",
      badges.communityFeedback === 0,
    );
  }

  const cartManager = window.CRM?.cartManager;
  if (cartManager) {
    $("#iconCount").text(badges.cart.length);
    cartManager.updateCartDropdown(badges.cart);
    cartManager.animateCartIcon();
  }
}

/** Browsers send the timer-jobs fallback at most once per server interval. */
function runTimerJobs(intervalMinutes: number): void {
  const key = `crm.timerJobs.lastRun.${window.CRM?.root}.${window.CRM?.userId}`;
  const now = Date.now();
  try {
    if (intervalMinutes > 0 && now - Number(localStorage.getItem(key) ?? 0) < intervalMinutes * 60_000) {
      return;
    }
  } catch {
    // Storage blocked: fall through and let the server rate limit decide.
  }
  apiRequestV1({
    method: "POST",
    path: "background/timerjobs",
    suppressErrorDialog: true,
    success: () => {
      try {
        localStorage.setItem(key, String(now));
      } catch {
        // Storage blocked: the server rate limiter still applies.
      }
    },
  });
}

/** One request for every header count; the cart, calendar, finance, self-registration and feedback badges all read it. */
export function loadHeaderBadges(): Promise<void> {
  if (!window.CRM?.userId) {
    return Promise.resolve();
  }
  // FullCalendar highlights today using the browser local date, not the server timezone.
  const today = new Date().toLocaleDateString("en-CA");
  return new Promise((resolve) => {
    (apiRequestV1({ method: "GET", path: `header/badges?date=${today}`, suppressErrorDialog: true }) as JQuery.jqXHR)
      .done((badges: HeaderBadges) => {
        applyBadges(badges);
        resolve();
      })
      .fail(() => {
        Promise.resolve(window.CRM?.cartManager?.refreshCartCount()).then(
          () => resolve(),
          () => resolve(),
        );
      });
  });
}

$(() => {
  window.CRM?.onLocalesReady?.(() => {
    // CRMJSOM.js creates window.CRM.dashboard after this bundle loads.
    if (window.CRM) {
      window.CRM.dashboard = Object.assign(window.CRM.dashboard ?? {}, {
        loadEventCounters: loadHeaderBadges,
        loadSelfRegisterPendingCount: loadHeaderBadges,
      });
    }
    loadHeaderBadges();
    if (window.CRM?.userId) {
      runTimerJobs(window.CRM.timerJobsMinIntervalMinutes ?? 0);
    }
  });
});
