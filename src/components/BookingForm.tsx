import { useEffect, useRef, useState, type SubmitEvent } from 'react';
import { url } from '../lib/url';
import { track } from '../lib/track';
import { input, label } from './formStyles';

interface Props {
  /** Form backend URL (server/form.php). The free slots come from slots.php next to it. */
  endpoint?: string;
  email: string;
  phone: string;
}

type Mode = 'osobne' | 'online';

/** A free slot as published by server/slots.php. Date and times are Slovak local time, `utc*` are for calendar files. */
interface Slot {
  id: number;
  date: string;
  time: string;
  end: string;
  minutes: number;
  /** 'both' leaves the choice between in person and online to the client. */
  mode: Mode | 'both';
  utc: string;
  utcEnd: string;
}

interface Booked {
  slot: Slot;
  mode: Mode;
  sentTo: string;
  /** False when the booking is stored but the confirmation e-mail could not be sent. */
  confirmed: boolean;
}

const MODE_LABELS: Record<Mode, string> = { osobne: 'Osobne', online: 'Online' };
const DAYS_STEP = 6;
const EVENT_TITLE = 'Koučing – Coaching Academy';

// The server sends Slovak dates, so they are formatted as they are (UTC in, UTC out), whatever the visitor's time zone.
const dayFormat = new Intl.DateTimeFormat('sk-SK', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });
const fullDayFormat = new Intl.DateTimeFormat('sk-SK', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
const capitalize = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);
const dayLabel = (date: string) => capitalize(dayFormat.format(new Date(`${date}T00:00:00Z`)));
const whenLabel = (slot: Slot) => `${capitalize(fullDayFormat.format(new Date(`${slot.date}T00:00:00Z`)))}, ${slot.time} – ${slot.end}`;

/** Downloads the session as an .ics file, which every calendar app can open. */
function downloadCalendarFile(slot: Slot, details: string) {
  const escape = (text: string) => text.replace(/[\\;,]/g, '\\$&').replace(/\n/g, '\\n');
  const stamp = new Date().toISOString().replace(/[-:]|\.\d+/g, '');
  const file = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Coaching Academy//Rezervacia//SK',
    'BEGIN:VEVENT',
    `UID:termin-${slot.id}-${slot.utc}@coachingacademy.sk`,
    `DTSTAMP:${stamp}`,
    `DTSTART:${slot.utc}`,
    `DTEND:${slot.utcEnd}`,
    `SUMMARY:${escape(EVENT_TITLE)}`,
    `DESCRIPTION:${escape(details)}`,
    'END:VEVENT',
    'END:VCALENDAR',
  ].join('\r\n');
  const link = document.createElement('a');
  link.href = URL.createObjectURL(new Blob([file], { type: 'text/calendar;charset=utf-8' }));
  link.download = 'koucing.ics';
  link.click();
  URL.revokeObjectURL(link.href);
}

const googleCalendarUrl = (slot: Slot, details: string) =>
  `https://calendar.google.com/calendar/render?action=TEMPLATE&text=${encodeURIComponent(EVENT_TITLE)}&dates=${slot.utc}/${slot.utcEnd}&details=${encodeURIComponent(details)}`;

export default function BookingForm({ endpoint, email, phone }: Props) {
  const [load, setLoad] = useState<'loading' | 'ready' | 'failed'>('loading');
  const [slots, setSlots] = useState<Slot[]>([]);
  /** What the client is told about each form of the session; set on the server (`booking_info`). */
  const [info, setInfo] = useState<Partial<Record<Mode, string>>>({});
  const [daysShown, setDaysShown] = useState(DAYS_STEP);
  const [chosenId, setChosenId] = useState<number | null>(null);
  const [mode, setMode] = useState<Mode>('osobne');
  const [status, setStatus] = useState<'idle' | 'sending' | 'error'>('idle');
  const [problem, setProblem] = useState('');
  const [booked, setBooked] = useState<Booked | null>(null);
  /** Once a slot was picked the form stays on the page, so what the visitor typed survives picking another one. */
  const [formOpen, setFormOpen] = useState(false);
  const formRef = useRef<HTMLFormElement>(null);

  const slotsUrl = endpoint ? new URL('slots.php', endpoint).href : undefined;

  async function loadSlots() {
    if (!slotsUrl) return;
    setLoad('loading');
    try {
      const res = await fetch(slotsUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
      const data = await res.json();
      if (!res.ok || !data.ok || !Array.isArray(data.slots)) throw new Error(String(res.status));
      setSlots(data.slots);
      setInfo(data.info ?? {});
      setLoad('ready');
    } catch {
      setLoad('failed');
    }
  }

  useEffect(() => {
    loadSlots();
  }, []);

  const chosen = slots.find((s) => s.id === chosenId) ?? null;
  const sessionMode: Mode = chosen && chosen.mode !== 'both' ? chosen.mode : mode;

  // Slots grouped by day, in the order the server sent them (soonest first).
  const days: { date: string; slots: Slot[] }[] = [];
  for (const slot of slots) {
    const last = days[days.length - 1];
    if (last && last.date === slot.date) last.slots.push(slot);
    else days.push({ date: slot.date, slots: [slot] });
  }

  function choose(slot: Slot) {
    setChosenId(slot.id);
    setFormOpen(true);
    setStatus('idle');
    setProblem('');
    // Wait for the form to be on the page, then bring it into view.
    requestAnimationFrame(() => formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
  }

  async function onSubmit(e: SubmitEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!endpoint || !chosen) return;
    const form = e.currentTarget;
    const data = new FormData(form);
    if (data.get('_gotcha')) return;

    setStatus('sending');
    setProblem('');
    try {
      const res = await fetch(endpoint, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
      const reply = await res.json().catch(() => ({}));
      if (res.ok && reply.ok) {
        setBooked({ slot: chosen, mode: sessionMode, sentTo: String(data.get('email') ?? ''), confirmed: reply.confirmed !== false });
        setStatus('idle');
        track('rezervacia_odoslana', { forma: sessionMode, minuty: chosen.minutes });
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
      }
      if (res.status === 409 && reply.error === 'taken') {
        // Somebody else was faster (or the slot was withdrawn): show what is free now and keep the typed details.
        setProblem('Tento termín si práve rezervoval niekto iný. Vyberte si prosím iný termín.');
        setChosenId(null);
        await loadSlots();
      } else if (res.status === 409 && reply.error === 'limit') {
        setProblem(`Na tento e-mail už máte rezervovaných viac termínov. Ak potrebujete ďalší, napíšte nám na ${email}.`);
      } else if (res.status === 429) {
        setProblem('Príliš veľa pokusov za krátky čas. Skúste to prosím znova o 15 minút.');
      } else if (res.status === 422) {
        setProblem('Skontrolujte prosím vyplnené údaje a skúste to znova.');
      } else {
        throw new Error(String(res.status));
      }
      setStatus('error');
    } catch {
      setProblem(`Rezerváciu sa nepodarilo odoslať. Skúste to znova alebo napíšte na ${email}.`);
      setStatus('error');
    }
  }

  // Without the form backend (e.g. local development without .env) there is nothing to book against.
  if (!endpoint) {
    return (
      <div className="rounded-3xl border border-sand-200 bg-white p-8">
        <p className="font-serif text-2xl text-brand-950">Termín si dohodneme osobne</p>
        <p className="mt-2 text-muted">
          Napíšte na <a href={`mailto:${email}`} className="text-brand-800 underline">{email}</a> alebo zavolajte na{' '}
          <a href={`tel:${phone.replace(/\s/g, '')}`} className="whitespace-nowrap text-brand-800 underline">{phone}</a>.
        </p>
      </div>
    );
  }

  if (booked) {
    const details = info[booked.mode] ?? MODE_LABELS[booked.mode];
    return (
      <div role="status" className="rounded-3xl border border-sand-200 bg-white p-8 text-center md:p-12">
        <p className="eyebrow">Rezervácia potvrdená</p>
        <p className="mt-3 font-serif text-3xl text-brand-950">Tešíme sa na stretnutie</p>
        <p className="mt-5 text-lg font-semibold text-brand-950">{whenLabel(booked.slot)}</p>
        <p className="mx-auto mt-2 max-w-lg text-muted">{details}</p>
        <p className="mx-auto mt-5 max-w-lg text-muted">
          {booked.confirmed
            ? `Potvrdenie sme vám poslali na ${booked.sentTo || 'váš e-mail'}. Ak termín potrebujete zmeniť alebo zrušiť, stačí naň odpovedať.`
            : `Termín je rezervovaný, potvrdenie e-mailom sa však nepodarilo odoslať. Ak potrebujete niečo zmeniť, napíšte na ${email}.`}
        </p>
        <div className="mt-8 flex flex-wrap justify-center gap-3">
          <button type="button" onClick={() => downloadCalendarFile(booked.slot, details)} className="btn-primary">
            Pridať do kalendára
          </button>
          <a href={googleCalendarUrl(booked.slot, details)} target="_blank" rel="noopener" className="btn-secondary">
            Google Kalendár
          </a>
        </div>
        <button
          type="button"
          onClick={() => {
            setBooked(null);
            setChosenId(null);
            setFormOpen(false);
            loadSlots();
          }}
          className="mt-6 text-sm font-semibold text-brand-900 underline"
        >
          Rezervovať ďalší termín
        </button>
      </div>
    );
  }

  return (
    <div>
      <h2 className="font-serif text-2xl font-semibold text-brand-950">1. Vyberte si termín</h2>

      {load === 'loading' && <p className="mt-4 text-muted" role="status">Načítavam voľné termíny…</p>}

      {load === 'failed' && (
        <div role="alert" className="mt-4 rounded-2xl border border-sand-200 bg-white p-6">
          <p className="text-brand-950">Voľné termíny sa nepodarilo načítať.</p>
          <p className="mt-1 text-muted">
            Skúste to znova, alebo napíšte na <a href={`mailto:${email}`} className="text-brand-800 underline">{email}</a>.
          </p>
          <button type="button" onClick={loadSlots} className="btn-secondary mt-4">Skúsiť znova</button>
        </div>
      )}

      {load === 'ready' && days.length === 0 && (
        <div className="mt-4 rounded-2xl border border-sand-200 bg-white p-6">
          <p className="text-brand-950">Momentálne nie sú vypísané žiadne voľné termíny.</p>
          <p className="mt-1 text-muted">Napíšte nám a termín si dohodneme individuálne.</p>
          <a href={url('/kontakt?tema=Individuálny koučing a mentoring#formular')} className="btn-secondary mt-4">Napísať správu</a>
        </div>
      )}

      {load === 'ready' && days.length > 0 && (
        <>
          <p className="mt-2 text-sm text-muted">Časy sú uvedené v slovenskom čase.</p>
          <div className="mt-5 space-y-3">
            {days.slice(0, daysShown).map((day) => (
              <section key={day.date} className="rounded-2xl border border-sand-200 bg-white p-5">
                <h3 className="font-serif text-lg font-semibold text-brand-950">{dayLabel(day.date)}</h3>
                <div className="mt-3 flex flex-wrap gap-2">
                  {day.slots.map((slot) => {
                    const active = slot.id === chosenId;
                    return (
                      <button
                        key={slot.id}
                        type="button"
                        aria-pressed={active}
                        onClick={() => choose(slot)}
                        className={`rounded-full border px-4 py-2 text-[15px] font-semibold transition-colors ${
                          active
                            ? 'border-brand-900 bg-brand-900 text-white'
                            : 'border-sand-300 bg-white text-brand-950 hover:border-brand-700 hover:bg-brand-50'
                        }`}
                      >
                        {slot.time}
                        {slot.mode !== 'both' && (
                          <>
                            {' '}
                            <span className={`ml-0.5 text-xs font-normal ${active ? 'text-white/80' : 'text-muted'}`}>
                              {MODE_LABELS[slot.mode].toLowerCase()}
                            </span>
                          </>
                        )}
                      </button>
                    );
                  })}
                </div>
              </section>
            ))}
          </div>
          {days.length > daysShown && (
            <button type="button" onClick={() => setDaysShown(daysShown + DAYS_STEP)} className="btn-secondary mt-5">
              Zobraziť ďalšie termíny
            </button>
          )}
        </>
      )}

      {formOpen && (
        <form ref={formRef} onSubmit={onSubmit} className="mt-12 grid scroll-mt-28 grid-cols-1 gap-5 sm:grid-cols-2">
          {/* `_form` tells the endpoint this is a booking of the slot `_termin`; `_forma` matters only for slots that leave the choice open. */}
          <input type="hidden" name="_form" value="booking" />
          <input type="hidden" name="_termin" value={chosen?.id ?? ''} />
          <input type="hidden" name="_forma" value={sessionMode} />
          <input type="text" name="_gotcha" tabIndex={-1} autoComplete="off" className="hidden" aria-hidden="true" />

          <h2 className="font-serif text-2xl font-semibold text-brand-950 sm:col-span-2">2. Vaše údaje</h2>

          <div className="rounded-2xl bg-sand-100/70 p-5 sm:col-span-2" aria-live="polite">
            {chosen ? (
              <>
                <p className="text-sm text-muted">Vybraný termín</p>
                <p className="mt-1 text-lg font-semibold text-brand-950">{whenLabel(chosen)}</p>
                <p className="mt-1 text-sm text-muted">
                  {chosen.minutes} minút{chosen.mode !== 'both' && ` · ${info[chosen.mode] ?? MODE_LABELS[chosen.mode]}`}
                </p>
              </>
            ) : (
              <p className="font-semibold text-brand-950">Vyberte si prosím termín v zozname vyššie.</p>
            )}
          </div>

          {chosen?.mode === 'both' && (
            <fieldset className="sm:col-span-2">
              <legend className={label}>Ako sa chcete stretnúť</legend>
              <div className="mt-1.5 grid gap-3 sm:grid-cols-2">
                {(['osobne', 'online'] as const).map((m) => (
                  <label
                    key={m}
                    className={`flex cursor-pointer items-start gap-3 rounded-xl border bg-white px-4 py-3 ${
                      m === mode ? 'border-brand-700 ring-2 ring-brand-700/15' : 'border-sand-300'
                    }`}
                  >
                    <input type="radio" name="forma" value={m} checked={m === mode} onChange={() => setMode(m)} className="mt-1 size-4 shrink-0 accent-brand-900" />
                    <span>
                      <span className="block font-medium text-brand-950">{MODE_LABELS[m]}</span>
                      {info[m] && <span className="mt-0.5 block text-sm text-muted">{info[m]}</span>}
                    </span>
                  </label>
                ))}
              </div>
            </fieldset>
          )}

          <div className="sm:col-span-2">
            <label htmlFor="meno" className={label}>Meno a priezvisko</label>
            <input id="meno" name="meno" required autoComplete="name" className={input} />
          </div>
          <div>
            <label htmlFor="email" className={label}>E-mail</label>
            <input id="email" name="email" type="email" required autoComplete="email" className={input} />
          </div>
          <div>
            <label htmlFor="telefon" className={label}>Telefón</label>
            <input id="telefon" name="telefon" type="tel" required autoComplete="tel" className={input} />
          </div>
          <div className="sm:col-span-2">
            <label htmlFor="poznamka" className={label}>
              Poznámka <span className="font-normal text-muted">(nepovinné)</span>
            </label>
            <textarea id="poznamka" name="poznamka" rows={3} className={input} />
          </div>

          <label className="flex items-start gap-3 text-sm text-muted sm:col-span-2">
            <input type="checkbox" name="suhlas" required className="mt-0.5 size-4 shrink-0 rounded accent-brand-900" />
            <span>
              Súhlasím so spracovaním osobných údajov za účelom rezervácie termínu podľa{' '}
              <a href={url('/gdpr')} className="text-brand-800 underline">zásad ochrany osobných údajov</a>.
            </span>
          </label>

          <div className="flex flex-wrap items-center gap-4 sm:col-span-2">
            <button type="submit" disabled={status === 'sending' || !chosen} className="btn-primary px-7 py-3.5 text-base disabled:opacity-60">
              {status === 'sending' ? 'Odosielam…' : 'Rezervovať termín'}
            </button>
            {problem && (
              <p role="alert" className="text-sm text-brand-700">{problem}</p>
            )}
          </div>
        </form>
      )}
    </div>
  );
}
