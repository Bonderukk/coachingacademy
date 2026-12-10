<?php
/**
 * Coaching sessions in the administration: the free slots offered on the website's booking page (/rezervacia)
 * and their bookings.
 *
 * Included by index.php for every `?a=slot…` action, after it has checked the sign-in and, for a POST, the CSRF
 * token. Like the rest of the administration: no JavaScript, every change is a POST, and client data is
 * decrypted only for display.
 */

if (!defined('CA_APP') || !isset($pdo, $user)) {
    http_response_code(404);
    exit;
}

// ---- Helpers -----------------------------------------------------------------------------------

/** "utorok 12. 1. 2027" */
function slot_day(string $startsUtc): string
{
    return explode(',', ca_slot_when($startsUtc))[0];
}

/** "10:00 – 11:00" */
function slot_hours(array $slot): string
{
    return ca_local($slot['starts_at'], 'H:i') . ' – ' . ca_local(ca_utc_plus($slot['starts_at'], $slot['minutes']), 'H:i');
}

/** The form of the session in words: what the slot offers, or what the client chose once it is booked. */
function slot_mode(array $slot): string
{
    $mode = $slot['booked_at'] !== null && $slot['booked_mode'] ? $slot['booked_mode'] : $slot['mode'];
    return CA_SLOT_MODES[$mode] ?? (string) $mode;
}

function slot_missing(string $user): void
{
    page('Nenájdené', '<section class="card narrow"><h1>Termín sa nenašiel</h1><p>Možno bol medzitým zmazaný.</p>'
        . '<p><a class="button" href="?a=slots">Späť na termíny</a></p></section>', $user, 404);
}

/** The booked slot named by the request, or a "not found" page. */
function slot_booked(PDO $pdo, string $user, $id): array
{
    $slot = ca_slot_load($pdo, $id);
    if ($slot === null || $slot['booked_at'] === null) {
        slot_missing($user);
    }
    return $slot;
}

$nowUtc = ca_now();

// ---- Adding free slots -------------------------------------------------------------------------

if ($action === 'slot_add') {
    if (!$isPost) {
        redirect('?a=slots');
    }
    $zone = new DateTimeZone('Europe/Bratislava');
    $day = DateTime::createFromFormat('!Y-m-d', is_string($_POST['date'] ?? null) ? $_POST['date'] : '', $zone);
    $minutes = filter_var($_POST['minutes'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 15, 'max_range' => 480]]);
    $weeks = filter_var($_POST['weeks'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 26]]);
    $mode = is_string($_POST['mode'] ?? null) && isset(CA_SLOT_MODES[$_POST['mode']]) ? $_POST['mode'] : '';

    // Start times as typed: "9:00, 10.30 14" gives 9:00, 10:30 and 14:00.
    $times = [];
    preg_match_all('/(\d{1,2})(?:[:.](\d{2}))?/', is_string($_POST['times'] ?? null) ? $_POST['times'] : '', $found, PREG_SET_ORDER);
    foreach ($found as $match) {
        $hour = (int) $match[1];
        $minute = isset($match[2]) ? (int) $match[2] : 0;
        if ($hour > 23 || $minute > 59) {
            $times = [];
            break;
        }
        $times[sprintf('%02d:%02d', $hour, $minute)] = [$hour, $minute];
    }
    if (!$day || $minutes === false || $weeks === false || $mode === '' || !$times || count($times) > 20) {
        redirect('?a=slots&err=1');
    }

    $added = 0;
    $skipped = 0;
    $overlap = $pdo->prepare('SELECT COUNT(*) FROM ca_slots WHERE starts_at < ? AND DATE_ADD(starts_at, INTERVAL minutes MINUTE) > ?');
    $insert = $pdo->prepare('INSERT INTO ca_slots (starts_at, minutes, mode, created_at) VALUES (?, ?, ?, ?)');
    for ($week = 0; $week < $weeks; $week++) {
        foreach ($times as $time) {
            // Local wall-clock time, so a weekly series keeps its hour across the change to summer time.
            $start = (clone $day)->modify('+' . ($week * 7) . ' days')->setTime($time[0], $time[1]);
            $startUtc = gmdate('Y-m-d H:i:s', $start->getTimestamp());
            $overlap->execute([ca_utc_plus($startUtc, $minutes), $startUtc]);
            // Skipped: a time that has passed, or one that runs into a slot that already exists.
            if ($start->getTimestamp() <= time() || (int) $overlap->fetchColumn() > 0) {
                $skipped++;
                continue;
            }
            try {
                $insert->execute([$startUtc, $minutes, $mode, $nowUtc]);
                $added++;
            } catch (PDOException $e) {
                // The same start was added from another window at the same moment.
                $skipped++;
            }
        }
    }
    if ($added > 0) {
        ca_event($pdo, $user, 'slot.added', null, 'počet: ' . $added . ', od ' . $day->format('j. n. Y'));
    }
    redirect('?a=slots&added=' . $added . '&skipped=' . $skipped);
}

// ---- Removing a free slot ----------------------------------------------------------------------

if ($action === 'slot_delete') {
    if (!$isPost) {
        redirect('?a=slots');
    }
    $slot = ca_slot_load($pdo, $_POST['id'] ?? '');
    if ($slot === null) {
        redirect('?a=slots');
    }
    // Only while it is free: a booking that arrived in the meantime must not vanish with it.
    $delete = $pdo->prepare('DELETE FROM ca_slots WHERE id = ? AND booked_at IS NULL');
    $delete->execute([$slot['id']]);
    if ($delete->rowCount() !== 1) {
        redirect('?a=slot&id=' . $slot['id'] . '&late=1');
    }
    ca_event($pdo, $user, 'slot.deleted', null, 'termín ' . ca_local($slot['starts_at']));
    redirect('?a=slots&deleted=1');
}

// ---- Cancelling a booking, erasing the client's data -------------------------------------------

if ($action === 'slot_cancel') {
    if (!$isPost) {
        redirect('?a=slots');
    }
    $slot = slot_booked($pdo, $user, $_POST['id'] ?? '');
    $upcoming = $slot['starts_at'] > $nowUtc;
    $offerAgain = $upcoming && ($_POST['keep'] ?? '') === '1';
    $email = (string) ($slot['client']['email'] ?? '');

    $mailed = '';
    if (!empty($_POST['notify']) && $upcoming && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $owners = ca_owner_addresses();
        $site = rtrim((string) $config['site_url'], '/');
        $body = "Dobrý deň,\n\nváš termín koučingu " . ca_slot_when($slot['starts_at'], $slot['minutes']) . " bol zrušený.\n\n"
            . "Nový termín si môžete vybrať na $site/rezervacia. Ak máte otázky, odpovedzte prosím na tento e-mail.\n\n"
            . $config['mail_from_name_public'] . "\n$site\n";
        $mailed = ca_send_mail('Zrušenie termínu koučingu: ' . ca_slot_when($slot['starts_at']), $body, $owners ? $owners[0] : '', $email) ? '1' : '0';
    }
    ca_slot_cancel($pdo, $slot['id'], $offerAgain, $user);
    redirect('?a=slots&cancelled=' . ($offerAgain ? 'free' : 'gone') . ($mailed !== '' ? '&mailed=' . $mailed : ''));
}

if ($action === 'slot_anonymize') {
    if (!$isPost) {
        redirect('?a=slots');
    }
    $slot = slot_booked($pdo, $user, $_POST['id'] ?? '');
    ca_slot_anonymize($pdo, $slot['id'], $user);
    redirect('?a=slot&id=' . $slot['id']);
}

// ---- Confirmation pages ------------------------------------------------------------------------

if ($action === 'slot_confirm') {
    $slot = slot_booked($pdo, $user, $_GET['id'] ?? '');
    $what = $_GET['do'] ?? '';
    $when = ca_slot_when($slot['starts_at'], $slot['minutes']);
    $hidden = csrf_field() . '<input type="hidden" name="id" value="' . $slot['id'] . '">';
    $back = '<a class="button ghost" href="?a=slot&amp;id=' . $slot['id'] . '">Späť</a>';

    if ($what === 'anonymize') {
        page('Vymazať osobné údaje?', '<section class="card narrow"><h1>Vymazať osobné údaje klienta?</h1>'
            . '<p>' . ca_e($when) . '</p><p>Vymaže sa meno, e-mail, telefón a poznámka klienta. Termín zostane v evidencii bez mena. Nedá sa to vrátiť späť.</p>'
            . '<form method="post" action="?a=slot_anonymize" class="row">' . $hidden . '<button class="button danger">Áno, vymazať</button>' . $back . '</form></section>', $user);
    }
    if ($what !== 'cancel') {
        slot_missing($user);
    }
    $upcoming = $slot['starts_at'] > $nowUtc;
    $hasEmail = $slot['anonymized_at'] === null && filter_var((string) ($slot['client']['email'] ?? ''), FILTER_VALIDATE_EMAIL);
    $name = (string) ($slot['client']['name'] ?? '');
    page('Zrušiť rezerváciu?', '<section class="card narrow wide"><h1>Zrušiť rezerváciu?</h1>'
        . '<p><b>' . ca_e($when) . '</b>' . ($name !== '' ? '<br>' . ca_e($name) : '') . '</p>'
        . '<form method="post" action="?a=slot_cancel" class="stack">' . $hidden
        . ($upcoming && $hasEmail
            ? '<label class="check"><input type="checkbox" name="notify" value="1" checked> Poslať klientovi e-mail, že termín je zrušený</label>'
            : '')
        . ($upcoming
            ? '<p class="muted">Termín môžete po zrušení znova ponúknuť na webe, alebo ho zmazať, ak v tom čase už nemôžete.</p>'
                . '<div class="row"><button class="button" name="keep" value="1">Zrušiť a termín znova ponúknuť</button>'
                . '<button class="button ghost danger" name="keep" value="0">Zrušiť a termín zmazať</button>' . $back . '</div>'
            : '<p class="muted">Termín už prebehol. Záznam o rezervácii sa vymaže celý, vrátane údajov klienta.</p>'
                . '<div class="row"><button class="button danger" name="keep" value="0">Vymazať záznam</button>' . $back . '</div>')
        . '</form></section>', $user);
}

// ---- One booking -------------------------------------------------------------------------------

if ($action === 'slot') {
    $slot = ca_slot_load($pdo, $_GET['id'] ?? '');
    if ($slot === null) {
        slot_missing($user);
    }
    if ($slot['booked_at'] === null) {
        redirect('?a=slots');
    }
    $client = $slot['client'];
    $gone = $slot['anonymized_at'] !== null;
    $upcoming = $slot['starts_at'] > $nowUtc;
    $when = ca_slot_when($slot['starts_at'], $slot['minutes']);

    if ($gone) {
        $who = '<p class="muted">Osobné údaje boli vymazané ' . ca_e(ca_local($slot['anonymized_at'])) . '.</p>';
    } else {
        $email = (string) ($client['email'] ?? '');
        $mailto = 'mailto:' . rawurlencode($email) . '?subject=' . rawurlencode('Koučing ' . ca_slot_when($slot['starts_at']) . ' – Coaching Academy');
        $who = '<dl>'
            . '<dt>Meno</dt><dd>' . ca_e($client['name'] ?? '') . '</dd>'
            . '<dt>E-mail</dt><dd><a href="' . ca_e($mailto) . '">' . ca_e($email) . '</a></dd>'
            . (($client['phone'] ?? '') !== '' ? '<dt>Telefón</dt><dd>' . ca_e($client['phone']) . '</dd>' : '')
            . (($client['note'] ?? '') !== '' ? '<dt>Poznámka</dt><dd class="pre">' . ca_e($client['note']) . '</dd>' : '')
            . '</dl><p><a class="button ghost" href="' . ca_e($mailto) . '">Napísať klientovi</a></p>';
    }

    page('Rezervácia ' . $when, '<p><a href="?a=slots">← Všetky termíny</a></p>'
        . '<h1>' . ca_e(slot_day($slot['starts_at'])) . ', ' . ca_e(slot_hours($slot)) . ' '
        . '<span class="badge ' . ($upcoming ? 'st-booked">Rezervovaný' : 'st-done">Prebehol') . '</span></h1>'
        . '<p class="muted">Rezervované ' . ca_e(ca_local($slot['booked_at'])) . ' cez web</p>'
        . (isset($_GET['late']) ? '<p class="alert" role="alert">Tento termín si medzitým niekto rezervoval, preto sa nezmazal.</p>' : '')
        . '<div class="grid"><section class="card"><h2>Termín</h2><dl>'
        . '<dt>Deň</dt><dd>' . ca_e(slot_day($slot['starts_at'])) . '</dd>'
        . '<dt>Čas</dt><dd>' . ca_e(slot_hours($slot)) . ' <span class="muted">(' . $slot['minutes'] . ' min)</span></dd>'
        . '<dt>Forma</dt><dd>' . ca_e(slot_mode($slot)) . '</dd></dl>'
        . '<p><a class="button ghost danger" href="?a=slot_confirm&amp;do=cancel&amp;id=' . $slot['id'] . '">'
        . ($upcoming ? 'Zrušiť rezerváciu' : 'Vymazať záznam') . '</a></p></section>'
        . '<section class="card"><h2>Klient</h2>' . $who . '</section></div>'
        . '<section class="card quiet"><h2>Ochrana osobných údajov</h2>'
        . '<p class="muted">Osobné údaje klienta sa vymažú automaticky ' . (int) $config['retention_booking_months']
        . ' mesiacov po termíne. Ak klient požiada o výmaz skôr, urobte to tu.</p>'
        . ($gone ? '' : '<div class="row"><a class="button ghost" href="?a=slot_confirm&amp;do=anonymize&amp;id=' . $slot['id'] . '">Vymazať osobné údaje</a></div>')
        . '</section>', $user);
}

// ---- All slots ---------------------------------------------------------------------------------

$minHours = max(0, (int) $config['booking_min_hours']);
$deadline = ca_slot_deadline();

// What the last action did, said in a line above the list.
$notice = '';
if (isset($_GET['err'])) {
    $notice = '<p class="alert" role="alert">Termíny sa nepodarilo pridať. Skontrolujte deň a časy začiatku, napr. 9:00, 10:30, 14:00.</p>';
} elseif (isset($_GET['added'])) {
    $added = (int) $_GET['added'];
    $skipped = (int) ($_GET['skipped'] ?? 0);
    $notice = '<p class="' . ($added > 0 ? 'notice' : 'alert') . '" role="status">Pridané termíny: ' . $added . '.'
        . ($skipped > 0 ? ' Preskočené: ' . $skipped . ' (čas už uplynul alebo sa prekrýva s iným termínom).' : '') . '</p>';
} elseif (isset($_GET['deleted'])) {
    $notice = '<p class="notice" role="status">Voľný termín je zmazaný.</p>';
} elseif (isset($_GET['cancelled'])) {
    $mailed = $_GET['mailed'] ?? '';
    $notice = '<p class="' . ($mailed === '0' ? 'alert' : 'notice') . '" role="status">Rezervácia je zrušená'
        . ($_GET['cancelled'] === 'free' ? ' a termín je znova voľný.' : ' a termín je zmazaný.')
        . ($mailed === '1' ? ' Klientovi odišiel e-mail.' : ($mailed === '0' ? ' E-mail klientovi sa NEPODARILO odoslať, dajte mu prosím vedieť sami.' : '')) . '</p>';
}

$options = function (array $choices, $selected): string {
    $html = '';
    foreach ($choices as $value => $label) {
        $html .= '<option value="' . ca_e((string) $value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . ca_e($label) . '</option>';
    }
    return $html;
};
$repeat = [1 => 'neopakovať'];
foreach ([2, 3, 4, 6, 8, 10, 12] as $n) {
    $repeat[$n] = 'každý týždeň, spolu ' . $n . '×';
}
$form = '<section class="card"><h2>Pridať voľné termíny</h2>'
    . '<form method="post" action="?a=slot_add" class="fields">' . csrf_field()
    . '<label>Deň<input type="date" name="date" required min="' . date('Y-m-d') . '"></label>'
    . '<label>Začiatky<input name="times" required placeholder="9:00, 10:30, 14:00" autocomplete="off"></label>'
    . '<label>Dĺžka<select name="minutes">' . $options([45 => '45 minút', 60 => '60 minút', 75 => '75 minút', 90 => '90 minút', 120 => '2 hodiny'], 60) . '</select></label>'
    . '<label>Forma<select name="mode">' . $options(['both' => 'Osobne alebo online (vyberie si klient)', 'osobne' => 'Len osobne', 'online' => 'Len online'], 'both') . '</select></label>'
    . '<label>Opakovanie<select name="weeks">' . $options($repeat, 1) . '</select></label>'
    . '<button class="button">Pridať</button></form>'
    . '<p class="muted hint">Viac začiatkov v jednom dni oddeľte čiarkou. Termíny sa hneď zobrazia na webe na stránke Rezervácia termínu. '
    . ($minHours > 0 ? 'Rezervovať sa dajú najneskôr ' . $minHours . ' hodín pred začiatkom.' : '') . '</p></section>';

// Upcoming slots, free and booked. Those that started within the last two hours stay visible while they run.
$query = $pdo->prepare('SELECT * FROM ca_slots WHERE starts_at > ? ORDER BY starts_at LIMIT 500');
$query->execute([ca_utc_plus($nowUtc, -120)]);
$rows = '';
$free = 0;
$booked = 0;
foreach (array_map('ca_slot_hydrate', $query->fetchAll()) as $slot) {
    if ($slot['booked_at'] === null) {
        $free++;
        $state = '<span class="badge st-free">Voľný</span>'
            . ($slot['starts_at'] <= $deadline ? ' <span class="muted">na webe sa už neponúka</span>' : '');
        $act = '<form method="post" action="?a=slot_delete">' . csrf_field() . '<input type="hidden" name="id" value="' . $slot['id'] . '">'
            . '<button class="link danger">Zmazať</button></form>';
    } else {
        $booked++;
        $name = $slot['anonymized_at'] !== null ? 'údaje vymazané' : (string) ($slot['client']['name'] ?? '');
        $state = '<span class="badge st-booked">Rezervovaný</span> ' . ca_e($name);
        $act = '<a href="?a=slot&amp;id=' . $slot['id'] . '">Zobraziť</a>';
    }
    $rows .= '<tr><td data-label="Deň">' . ca_e(slot_day($slot['starts_at'])) . '</td>'
        . '<td data-label="Čas"><b>' . ca_e(slot_hours($slot)) . '</b></td>'
        . '<td data-label="Forma">' . ca_e(slot_mode($slot)) . '</td>'
        . '<td data-label="Stav">' . $state . '</td><td class="num">' . $act . '</td></tr>';
}

// Sessions that already took place (bookings only; unused slots are dropped a day after they pass).
$query = $pdo->prepare('SELECT * FROM ca_slots WHERE booked_at IS NOT NULL AND starts_at <= ? ORDER BY starts_at DESC LIMIT 100');
$query->execute([ca_utc_plus($nowUtc, -120)]);
$past = '';
foreach (array_map('ca_slot_hydrate', $query->fetchAll()) as $slot) {
    $past .= '<tr><td data-label="Deň">' . ca_e(slot_day($slot['starts_at'])) . '</td><td data-label="Čas">' . ca_e(slot_hours($slot)) . '</td>'
        . '<td data-label="Forma">' . ca_e(slot_mode($slot)) . '</td>'
        . '<td data-label="Klient">' . ($slot['anonymized_at'] !== null ? '<span class="muted">údaje vymazané</span>' : ca_e($slot['client']['name'] ?? '')) . '</td>'
        . '<td class="num"><a href="?a=slot&amp;id=' . $slot['id'] . '">Zobraziť</a></td></tr>';
}

page('Termíny', '<h1>Termíny koučingu</h1>' . $notice . $form
    . '<h2>Najbližšie termíny <span class="muted count">voľné: ' . $free . ' · rezervované: ' . $booked . '</span></h2>'
    . '<div class="table-wrap"><table class="orders"><thead><tr><th>Deň</th><th>Čas</th><th>Forma</th><th>Stav</th><th></th></tr></thead><tbody>'
    . ($rows ?: '<tr><td colspan="5" class="empty">Zatiaľ žiadne termíny. Pridajte prvé vo formulári vyššie.</td></tr>')
    . '</tbody></table></div>'
    . ($past !== '' ? '<h2 class="gap">Uplynulé rezervácie</h2><div class="table-wrap"><table class="orders"><thead><tr><th>Deň</th><th>Čas</th><th>Forma</th><th>Klient</th><th></th></tr></thead><tbody>'
        . $past . '</tbody></table></div>' : ''), $user);
