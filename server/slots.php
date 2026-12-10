<?php
/**
 * Free coaching-session slots for the booking page of coachingacademy.sk (/rezervacia).
 *
 * Read-only and public: it lists the times that can still be booked and nothing about who booked what.
 * Dad adds the slots in the administration (admin/ → Termíny). Booking one is a POST to form.php
 * with `_form=booking`.
 */

define('CA_APP', true);
require __DIR__ . '/lib/app.php';

ca_cors('GET, OPTIONS');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
// The list changes with every booking, so it must never come from a cache.
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method']);
    exit;
}

try {
    $pdo = ca_db();
    if (!$pdo || ca_key() === null) {
        throw new RuntimeException('the database or data_key is not set up');
    }
    $slots = ca_slots_free($pdo);
} catch (Throwable $e) {
    error_log('slots.php: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'unavailable']);
    exit;
}

$config = ca_config();
echo json_encode([
    'ok' => true,
    'slots' => $slots,
    // What the client is told about each form of the session (also used in the confirmation e-mail).
    'info' => is_array($config['booking_info']) ? $config['booking_info'] : [],
], JSON_UNESCAPED_UNICODE);
