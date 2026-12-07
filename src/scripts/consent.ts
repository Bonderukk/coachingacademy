// Site-side glue for Cookiebot, which shows the consent banner and tells Google's tags what is allowed
// (src/components/Tracking.astro). Two things are left to us: the footer's "Nastavenia cookies" button,
// and removing Google's cookies when a visitor withdraws a consent given earlier.

declare global {
  interface Window {
    dataLayer?: unknown[];
    Cookiebot?: {
      /** Reopens the banner so the visitor can change or withdraw consent. */
      renew(): void;
      /** True once the visitor has made a choice. */
      hasResponse?: boolean;
      consent?: { preferences: boolean; statistics: boolean; marketing: boolean };
    };
  }
}

function clearCookies(pattern: RegExp) {
  const host = location.hostname;
  const domains = ['', host, `.${host}`, `.${host.replace(/^www\./, '')}`];
  for (const cookie of document.cookie.split(';')) {
    const name = cookie.split('=')[0].trim();
    if (!pattern.test(name)) continue;
    for (const domain of domains) document.cookie = `${name}=; Max-Age=0; path=/${domain ? `; domain=${domain}` : ''}`;
  }
}

// Google Analytics keeps _ga and _ga_*, Google Ads _gcl_*.
function removeDisallowedCookies() {
  const consent = window.Cookiebot?.consent;
  if (!consent) return;
  if (!consent.statistics) clearCookies(/^(_ga|_gid)/);
  if (!consent.marketing) clearCookies(/^(_gcl_|_gac_)/);
}

export function initConsent() {
  // Fired on every page once the choice is known, and again whenever the visitor changes it.
  window.addEventListener('CookiebotOnConsentReady', removeDisallowedCookies);
  if (window.Cookiebot?.hasResponse) removeDisallowedCookies();

  for (const opener of document.querySelectorAll<HTMLElement>('[data-cookie-settings]')) {
    opener.addEventListener('click', () => window.Cookiebot?.renew());
  }

  // The choice kept by the banner this site had before Cookiebot.
  try {
    localStorage.removeItem('ca-consent');
  } catch {
    // storage blocked: nothing to remove
  }
}
