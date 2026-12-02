// Cookie consent for Google Tag Manager (Google Analytics 4 + Google Ads).
// GTM is injected only after the visitor accepts. The choice is kept in localStorage for a year;
// the footer's "Nastavenia cookies" button reopens the banner so consent can be withdrawn as easily as given.

type Choice = 'granted' | 'denied';

const KEY = 'ca-consent';
const MAX_AGE = 365 * 24 * 60 * 60 * 1000;

declare global {
  interface Window {
    dataLayer?: unknown[];
  }
}

// Google's gtag() helper: it must push the `arguments` object itself, not a copy.
function gtag(..._args: unknown[]) {
  (window.dataLayer ??= []).push(arguments);
}

const signals = (value: Choice) => ({
  ad_storage: value,
  ad_user_data: value,
  ad_personalization: value,
  analytics_storage: value,
});

function readChoice(): Choice | null {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null');
    if ((saved?.choice === 'granted' || saved?.choice === 'denied') && Date.now() - saved.at < MAX_AGE) return saved.choice;
  } catch {
    // storage blocked or corrupt: ask again
  }
  return null;
}

function saveChoice(choice: Choice) {
  try {
    localStorage.setItem(KEY, JSON.stringify({ choice, at: Date.now() }));
  } catch {
    // storage blocked: the choice holds for this page view only
  }
}

let loaded = false;

function loadGtm(id: string) {
  if (loaded) return;
  loaded = true;
  gtag('consent', 'default', signals('denied'));
  gtag('consent', 'update', signals('granted'));
  // The container's install code: gtm.js plus gtag('js', …)
  gtag('js', new Date());
  const script = document.createElement('script');
  script.async = true;
  script.src = `https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(id)}`;
  document.head.appendChild(script);
}

// Google Analytics (_ga, _ga_*) and Google Ads (_gcl_*) cookies, removed when consent is withdrawn.
function clearTrackingCookies() {
  const host = location.hostname;
  const domains = ['', host, `.${host}`, `.${host.replace(/^www\./, '')}`];
  for (const cookie of document.cookie.split(';')) {
    const name = cookie.split('=')[0].trim();
    if (!/^(_ga|_gid|_gcl_|_gac_)/.test(name)) continue;
    for (const domain of domains) document.cookie = `${name}=; Max-Age=0; path=/${domain ? `; domain=${domain}` : ''}`;
  }
}

export function initConsent() {
  const banner = document.getElementById('cookie-consent');
  const gtmId = banner?.dataset.gtm;
  if (!banner || !gtmId) return;

  const choice = readChoice();
  if (choice === 'granted') loadGtm(gtmId);
  else if (choice === null) banner.hidden = false;

  banner.addEventListener('click', (event) => {
    const button = (event.target as HTMLElement).closest<HTMLElement>('[data-consent]');
    if (!button) return;
    const next = button.dataset.consent as Choice;
    saveChoice(next);
    banner.hidden = true;
    if (next === 'granted') {
      loadGtm(gtmId);
    } else {
      clearTrackingCookies();
      // GTM can't be unloaded from a running page, so start a fresh one without it.
      if (loaded) {
        gtag('consent', 'update', signals('denied'));
        location.reload();
      }
    }
  });

  for (const opener of document.querySelectorAll<HTMLElement>('[data-cookie-settings]')) {
    opener.addEventListener('click', () => {
      banner.hidden = false;
      banner.querySelector<HTMLElement>('[data-consent="granted"]')?.focus();
    });
  }
}
