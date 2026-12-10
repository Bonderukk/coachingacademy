<?php
/**
 * Form endpoint for coachingacademy.sk (book orders, coaching-session bookings, contact, withdrawal).
 *
 * The website itself is static (GitHub Pages), so its forms POST here. This file lives on the
 * Websupport webhosting (dalibus_1) under the domain coachacademy.sk. The site's PUBLIC_FORM_ENDPOINT
 * points at https://coachacademy.sk/form.php.
 *
 * - Book orders (`_form=order`) are priced from the website's price list, stored in the database with
 *   the customer's data encrypted, and e-mailed to Dad. They show up in the administration (admin/).
 * - Session bookings (`_form=booking`) take one of the free slots that slots.php lists. The client's data is
 *   stored encrypted with the slot, Dad gets an e-mail and the client a confirmation.
 * - Contact and withdrawal messages are only e-mailed.
 *
 * Settings live in form-config.php (see form-config.example.php), which stays on the server only.
 * The forms follow Formspree's conventions: `_subject` (e-mail subject), `_gotcha` (honeypot),
 * `email` (the visitor's address, used as Reply-To) and the visible fields.
 */

define('CA_APP', true);
require __DIR__ . '/lib/app.php';

// At most this many submissions per visitor IP within the window (spam brake).
const RATE_LIMIT = 5;
const RATE_WINDOW_SECONDS = 15 * 60;

// Readable labels for the e-mail; fields not listed here are shown under their own name.
const LABELS = [
    'kniha' => 'Kniha',
    'pocet_kusov' => 'Počet kusov',
    'cena_spolu' => 'Cena spolu',
    'meno' => 'Meno a priezvisko',
    'email' => 'E-mail',
    'telefon' => 'Telefón',
    'ulica' => 'Ulica a číslo domu',
    'psc' => 'PSČ',
    'mesto' => 'Mesto / obec',
    'poznamka' => 'Poznámka',
    'tema' => 'Mám záujem o',
    'sprava' => 'Správa',
    'cislo_objednavky' => 'Číslo objednávky',
    'datum' => 'Dátum objednávky / prevzatia',
    'suhlas' => 'Súhlas s podmienkami',
];

function respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** A posted field as a string ('' when missing or not a plain value). */
function posted(string $key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

/** "25 €" or "1 250,50 €" as cents; null when it is not a number. */
function money_to_cents(string $text): ?int
{
    $number = str_replace(',', '.', (string) preg_replace('/[^0-9,.]/', '', $text));
    return is_numeric($number) ? (int) round($number * 100) : null;
}

$footer = "\n\n--\nOdoslané z webu coachingacademy.sk " . date('j. n. Y H:i')
    . "\nNa tento e-mail môžete priamo odpovedať, odpoveď pôjde odosielateľovi.\n";

// ---- Who may call us ---------------------------------------------------------------------------

// Only our own pages may submit (the list is CA_ALLOWED_ORIGINS in lib/app.php).
$fromOurSite = ca_cors('POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method']);
}
if (!$fromOurSite) {
    respond(403, ['ok' => false, 'error' => 'origin']);
}

// Bots fill the hidden honeypot field: pretend success and do nothing.
if (!empty($_POST['_gotcha'])) {
    respond(200, ['ok' => true]);
}

// Simple per-IP rate limit, stored in the temp directory under a keyed hash of the address.
$rateFile = sys_get_temp_dir() . '/ca-form-' . ca_ip_hash();
$now = time();
$recent = [];
if (is_readable($rateFile)) {
    $recent = array_filter(
        array_map('intval', explode(',', (string) file_get_contents($rateFile))),
        function ($t) use ($now) { return $t > $now - RATE_WINDOW_SECONDS; }
    );
}
if (count($recent) >= RATE_LIMIT) {
    respond(429, ['ok' => false, 'error' => 'rate']);
}
// Remove the records of visitors whose window has passed, so address hashes do not pile up.
foreach (glob(sys_get_temp_dir() . '/ca-form-*') ?: [] as $stale) {
    if (@filemtime($stale) < $now - RATE_WINDOW_SECONDS) {
        @unlink($stale);
    }
}

// Every form asks for the visitor's e-mail.
$visitorEmail = ca_one_line(posted('email'), 254);
if (!filter_var($visitorEmail, FILTER_VALIDATE_EMAIL)) {
    respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'email']);
}

// ---- Coaching session booking ------------------------------------------------------------------

if (posted('_form') === 'booking') {
    $client = [
        'name' => ca_one_line(posted('meno'), 120),
        'email' => $visitorEmail,
        'phone' => ca_one_line(posted('telefon'), 40),
        'note' => ca_text(posted('poznamka'), 2000),
    ];
    // The phone is required here: a session can change at short notice.
    foreach (['name' => 'meno', 'phone' => 'telefon'] as $key => $field) {
        if ($client[$key] === '') {
            respond(422, ['ok' => false, 'error' => 'invalid', 'field' => $field]);
        }
    }
    if (posted('suhlas') === '') {
        respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'suhlas']);
    }

    // The slots live in the database: without it (or without the encryption key) nothing can be booked.
    $pdo = null;
    try {
        $pdo = ca_db();
    } catch (Throwable $e) {
        error_log('form.php: booking: ' . $e->getMessage());
    }
    if (!$pdo || ca_key() === null) {
        respond(503, ['ok' => false, 'error' => 'unavailable']);
    }

    try {
        $slot = ca_slot_load($pdo, posted('_termin'));
        if ($slot === null || $slot['booked_at'] !== null || $slot['starts_at'] <= ca_slot_deadline()) {
            respond(409, ['ok' => false, 'error' => 'taken']);
        }
        // The slot decides the form of the session; only an open slot lets the client choose.
        $mode = $slot['mode'] === 'both' ? posted('_forma') : $slot['mode'];
        if (!in_array($mode, ['osobne', 'online'], true)) {
            respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'forma']);
        }
        if (ca_slot_count_for($pdo, $visitorEmail) >= max(1, (int) ca_config()['booking_max_per_email'])) {
            respond(409, ['ok' => false, 'error' => 'limit']);
        }
        if (!ca_slot_book($pdo, $slot['id'], $mode, $client)) {
            respond(409, ['ok' => false, 'error' => 'taken']);
        }
    } catch (Throwable $e) {
        error_log('form.php: booking not stored: ' . $e->getMessage());
        respond(500, ['ok' => false, 'error' => 'server']);
    }

    $config = ca_config();
    $when = ca_slot_when($slot['starts_at'], $slot['minutes']);
    $withDetails = !empty($config['mail_order_details']);

    // To Dad: the booking, with the client's data unless mail_order_details is off.
    $lines = [
        'Nová rezervácia termínu koučingu z webu coachingacademy.sk',
        '',
        'Termín: ' . $when . ' (' . $slot['minutes'] . ' min)',
        'Forma: ' . $mode,
        '',
    ];
    if ($withDetails) {
        array_push(
            $lines,
            'Meno a priezvisko: ' . $client['name'],
            'E-mail: ' . $client['email'],
            'Telefón: ' . $client['phone'],
            $client['note'] !== '' ? "Poznámka:\n" . $client['note'] : null,
            ''
        );
    }
    $lines[] = ($withDetails ? 'Rezervácia v administrácii: ' : 'Údaje klienta nájdete v administrácii: ')
        . rtrim((string) $config['admin_url'], '/') . '/?a=slot&id=' . $slot['id'];
    $body = implode("\n", array_filter($lines, function ($line) { return $line !== null; }))
        . ($withDetails ? $footer : "\n\n--\nOdoslané z webu coachingacademy.sk " . date('j. n. Y H:i') . "\n");
    $subject = 'Rezervácia termínu: ' . ca_local($slot['starts_at'], 'j. n. Y H:i') . ($withDetails ? ' – ' . $client['name'] : '');
    $sent = ca_send_mail($subject, $body, $withDetails ? $visitorEmail : '');

    // To the client: the confirmation. Replies go to Dad.
    $info = is_array($config['booking_info']) ? $config['booking_info'] : [];
    $owners = ca_owner_addresses();
    $confirmation = "Dobrý deň,\n\nďakujeme za rezerváciu. Váš termín koučingu je potvrdený.\n\n"
        . 'Termín: ' . $when . "\n"
        . 'Forma: ' . (isset($info[$mode]) ? $info[$mode] : $mode) . "\n\n"
        . "Ak potrebujete termín zmeniť alebo zrušiť, odpovedzte prosím na tento e-mail.\n\n"
        . "Tešíme sa na stretnutie.\n\n" . $config['mail_from_name_public'] . "\n" . $config['site_url'] . "\n";
    $confirmed = ca_send_mail('Potvrdenie rezervácie: koučing ' . $when, $confirmation, $owners ? $owners[0] : '', $visitorEmail);

    try {
        if (!$sent) {
            ca_event($pdo, 'web', 'booking.mail_failed', null, 'termín ' . ca_local($slot['starts_at']));
        }
        ca_retention($pdo);
    } catch (Throwable $e) {
        error_log('form.php: ' . $e->getMessage());
    }
    $recent[] = $now;
    @file_put_contents($rateFile, implode(',', $recent), LOCK_EX);
    respond(200, ['ok' => true, 'when' => $when, 'mode' => $mode, 'confirmed' => $confirmed]);
}

// ---- Book order --------------------------------------------------------------------------------

if (posted('_form') === 'order') {
    $quantity = filter_var(posted('pocet_kusov'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    $customer = [
        'name' => ca_one_line(posted('meno'), 120),
        'email' => $visitorEmail,
        'phone' => ca_one_line(posted('telefon'), 40),
        'street' => ca_one_line(posted('ulica'), 150),
        'zip' => ca_one_line(posted('psc'), 12),
        'city' => ca_one_line(posted('mesto'), 100),
        'note' => ca_text(posted('poznamka'), 2000),
    ];
    if ($quantity === false) {
        respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'pocet_kusov']);
    }
    if ($customer['name'] === '') {
        respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'meno']);
    }
    if (posted('suhlas') === '') {
        respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'suhlas']);
    }

    // Price the order from the website's price list, never from what the browser sent.
    $productId = ca_one_line(posted('_produkt'), 80);
    $variantIndex = filter_var(posted('_variant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
    $deliveryId = ca_one_line(posted('_doprava'), 40);
    $claimedTotal = ca_one_line(posted('cena_spolu'), 40);
    $product = null;
    $variant = null;
    $catalog = ca_catalog();
    foreach ($catalog['products'] ?? [] as $candidate) {
        if ($candidate['id'] === $productId && $variantIndex !== false && isset($candidate['variants'][$variantIndex])) {
            $product = $candidate;
            $variant = $candidate['variants'][$variantIndex];
        }
    }

    // How the book gets to the customer. A form without a choice (an older copy of the page) means post.
    $deliveryOptions = ca_delivery_options($catalog);
    $byEmail = ['label' => 'PDF e-mailom', 'price' => 0.0, 'address' => false];

    if ($variant !== null) {
        $digital = !empty($variant['digital']);
        $delivery = $digital ? $byEmail : ($deliveryOptions[$deliveryId] ?? reset($deliveryOptions));
        $unit = (int) round($variant['price'] * 100);
        $shipping = (int) round($delivery['price'] * 100);
        $order = [
            'product_id' => $productId,
            'item' => mb_substr(count($product['variants']) > 1 ? $product['title'] . ' – ' . $variant['label'] : $product['title'], 0, 255),
            'digital' => $digital,
            'delivery' => $delivery['label'],
            'quantity' => $quantity,
            'unit_cents' => $unit,
            'shipping_cents' => $shipping,
            'total_cents' => $unit * $quantity + $shipping,
            'price_note' => null,
        ];
        if ($claimedTotal !== '' && money_to_cents($claimedTotal) !== $order['total_cents']) {
            $order['price_note'] = "Zákazníkovi sa na webe zobrazila iná suma ($claimedTotal). Skontrolujte cenu.";
        }
    } else {
        // The price list could not be loaded, or it does not know this book. Never lose the order:
        // keep what the browser sent and flag it for a manual check.
        $digital = isset($_POST['_digital']) ? posted('_digital') === '1' : ($customer['street'] === '' && $customer['city'] === '');
        $delivery = $digital ? $byEmail : ($deliveryOptions[$deliveryId] ?? reset($deliveryOptions));
        $order = [
            'product_id' => $productId,
            'item' => ca_one_line(posted('kniha'), 255) ?: 'Kniha (neuvedená)',
            'digital' => $digital,
            'delivery' => $delivery['label'],
            'quantity' => $quantity,
            'unit_cents' => null,
            'shipping_cents' => null,
            'total_cents' => money_to_cents($claimedTotal),
            'price_note' => 'Cenu sa nepodarilo overiť podľa cenníka na webe. Skontrolujte ju.',
        ];
    }
    $needsAddress = !$order['digital'] && $delivery['address'];
    if ($needsAddress && ($customer['street'] === '' || $customer['zip'] === '' || $customer['city'] === '')) {
        respond(422, ['ok' => false, 'error' => 'invalid', 'field' => 'adresa']);
    }
    if (!$needsAddress) {
        // Data minimisation: an address nobody needs is not kept.
        $customer['street'] = $customer['zip'] = $customer['city'] = '';
    }

    // Store it. A database problem must not stop the order: it still goes out by e-mail.
    $stored = null;
    $pdo = null;
    try {
        $pdo = ca_db();
        if ($pdo) {
            $stored = ca_order_create($pdo, $order, $customer);
        }
    } catch (Throwable $e) {
        error_log('form.php: order not stored: ' . $e->getMessage());
    }

    // With mail_order_details off, a stored order is announced without personal data: the customer is in the
    // administration. An order that could not be stored always goes out in full, otherwise it would be lost.
    $withDetails = !$stored || !empty(ca_config()['mail_order_details']);
    $lines = [
        'Nová objednávka z webu coachingacademy.sk',
        '',
        $stored ? 'Číslo objednávky: ' . $stored['number'] : null,
        'Kniha: ' . $order['item'],
        'Počet kusov: ' . $quantity,
        'Doručenie: ' . $order['delivery'],
        'Cena spolu: ' . ca_money($order['total_cents'])
            . ($order['unit_cents'] !== null ? ' (' . ca_price_breakdown($order['unit_cents'], $quantity, $order['shipping_cents']) . ')' : ''),
        $order['price_note'] ? 'POZOR: ' . $order['price_note'] : null,
        '',
    ];
    if ($withDetails) {
        array_push(
            $lines,
            'Meno a priezvisko: ' . $customer['name'],
            'E-mail: ' . $customer['email'],
            $customer['phone'] !== '' ? 'Telefón: ' . $customer['phone'] : null,
            $needsAddress ? 'Adresa: ' . $customer['street'] . ', ' . $customer['zip'] . ' ' . $customer['city'] : null,
            $customer['note'] !== '' ? "Poznámka:\n" . $customer['note'] : null,
            ''
        );
    }
    $lines[] = $stored
        ? ($withDetails ? 'Objednávka v administrácii: ' : 'Údaje zákazníka nájdete v administrácii: ') . rtrim((string) ca_config()['admin_url'], '/') . '/?a=order&id=' . $stored['id']
        : (ca_config()['db'] ? 'POZOR: Objednávku sa nepodarilo uložiť do administrácie, je iba v tomto e-maile.' : null);
    $body = implode("\n", array_filter($lines, function ($line) { return $line !== null; }))
        . ($withDetails ? $footer : "\n\n--\nOdoslané z webu coachingacademy.sk " . date('j. n. Y H:i') . "\n");
    $subject = ($stored ? 'Objednávka č. ' . $stored['number'] : 'Objednávka knihy') . ': ' . $order['item'] . ' × ' . $quantity
        // Personal pickup is worth seeing in the inbox already.
        . ($order['digital'] || $needsAddress ? '' : ' – ' . mb_strtolower($order['delivery']));
    $sent = ca_send_mail($subject, $body, $withDetails ? $visitorEmail : '');

    if (!$stored && !$sent) {
        respond(500, ['ok' => false, 'error' => 'mail']);
    }
    if ($pdo && $stored) {
        try {
            if (!$sent) {
                ca_event($pdo, 'web', 'order.mail_failed', $stored['id']);
            }
            ca_retention($pdo);
        } catch (Throwable $e) {
            error_log('form.php: ' . $e->getMessage());
        }
    }
    $recent[] = $now;
    @file_put_contents($rateFile, implode(',', $recent), LOCK_EX);
    respond(200, $stored ? ['ok' => true, 'order' => $stored['number']] : ['ok' => true]);
}

// ---- Contact and withdrawal messages -----------------------------------------------------------

// Collect the visible fields in the order they were sent.
$lines = [];
$fieldCount = 0;
foreach ($_POST as $key => $value) {
    if (!is_string($key) || $key === '' || $key[0] === '_' || !is_string($value)) {
        continue;
    }
    if (++$fieldCount > 30) {
        break;
    }
    $label = LABELS[$key] ?? ca_one_line($key, 60);
    $value = ca_text($value);
    if ($key === 'suhlas') {
        $value = 'áno';
    }
    if ($value === '') {
        continue;
    }
    $lines[] = strpos($value, "\n") === false ? "$label: $value" : "$label:\n$value\n";
}

$subject = ca_one_line(posted('_subject'), 150);
if ($subject === '') {
    $subject = 'Správa z webu coachingacademy.sk';
}

if (!ca_send_mail($subject, implode("\n", $lines) . $footer, $visitorEmail)) {
    respond(500, ['ok' => false, 'error' => 'mail']);
}

$recent[] = $now;
@file_put_contents($rateFile, implode(',', $recent), LOCK_EX);
respond(200, ['ok' => true]);
