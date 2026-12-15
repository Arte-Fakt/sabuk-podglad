<?php
/**
 * SABUK – obsługa formularza kontaktowego.
 * Adres odbiorcy i nadawcy NIE są zapisane w tym pliku: wczytuje je kontakt-config.php,
 * który tworzy automatycznie wysyłka z GitHuba (sekrety FORM_TO i FORM_FROM).
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');

function odpowiedz(bool $ok, string $wiadomosc, int $kod = 200): void {
    http_response_code($kod);
    echo json_encode(['ok' => $ok, 'message' => $wiadomosc], JSON_UNESCAPED_UNICODE);
    exit;
}
function dlugosc(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    odpowiedz(false, 'Nieprawidłowe żądanie.', 405);
}

$plikKonfiguracji = __DIR__ . '/kontakt-config.php';
$konfiguracja = is_file($plikKonfiguracji) ? require $plikKonfiguracji : [];
$do  = is_array($konfiguracja) ? trim((string)($konfiguracja['to'] ?? '')) : '';
$od  = is_array($konfiguracja) ? trim((string)($konfiguracja['from'] ?? '')) : '';
$host = preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'sabuk.eu'));
if ($od === '') { $od = 'noreply@' . $host; }

if ($do === '' || !filter_var($do, FILTER_VALIDATE_EMAIL)) {
    odpowiedz(false, 'Formularz nie jest jeszcze skonfigurowany. Napisz bezpośrednio na office@sabuk.eu.', 500);
}

// Pułapka na boty: to pole jest ukryte dla ludzi
if (!empty($_POST['fax_nr'])) {
    odpowiedz(true, 'Dziękujemy! Wiadomość została wysłana.');
}

$email  = trim(str_replace(["\r", "\n"], '', (string)($_POST['email'] ?? '')));
$tresc  = trim((string)($_POST['msg'] ?? ''));
$www    = substr(trim(str_replace(["\r", "\n"], '', (string)($_POST['www'] ?? ''))), 0, 200);
$zgoda  = !empty($_POST['consent']);
$strona = substr(trim(str_replace(["\r", "\n"], '', (string)($_POST['page'] ?? ''))), 0, 200);

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) odpowiedz(false, 'Podaj poprawny adres e-mail.', 422);
if (dlugosc($tresc) < 5)    odpowiedz(false, 'Napisz kilka słów wiadomości.', 422);
if (dlugosc($tresc) > 5000) odpowiedz(false, 'Wiadomość jest za długa (maks. 5000 znaków).', 422);
if (!$zgoda)                odpowiedz(false, 'Zaznacz zgodę na przetwarzanie danych.', 422);

// Proste ograniczenie: jedna wiadomość na 30 s z jednego adresu IP
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'nieznany');
$znacznik = sys_get_temp_dir() . '/sabuk_formularz_' . md5($ip);
if (is_file($znacznik) && time() - (int)filemtime($znacznik) < 30) {
    odpowiedz(false, 'Odczekaj chwilę przed wysłaniem kolejnej wiadomości.', 429);
}
@touch($znacznik);

$temat = '=?UTF-8?B?' . base64_encode('Zapytanie ze strony sabuk.eu') . '?=';
$cialo = "Nowe zapytanie z formularza na stronie sabuk.eu\n\n"
       . "E-mail nadawcy: {$email}\n"
       . 'Strona www: ' . ($www !== '' ? $www : '(nie podano)') . "\n"
       . "Wysłano ze strony: {$strona}\n"
       . 'Data: ' . date('Y-m-d H:i') . "\n\n"
       . "Wiadomość:\n{$tresc}\n\n"
       . "---\nAby odpowiedzieć, kliknij „Odpowiedz” – wiadomość trafi na adres {$email}.\n";
$naglowki = implode("\r\n", [
    'From: =?UTF-8?B?' . base64_encode('SABUK – formularz') . '?= <' . $od . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
]);

$wyslano = @mail($do, $temat, $cialo, $naglowki, '-f' . $od);
if (!$wyslano) {
    // niektóre serwery nie pozwalają ustawić nadawcy przez -f
    $wyslano = @mail($do, $temat, $cialo, $naglowki);
}

if ($wyslano) {
    odpowiedz(true, 'Dziękujemy! Wiadomość została wysłana. Odpowiemy najszybciej, jak to możliwe.');
}
odpowiedz(false, 'Nie udało się wysłać wiadomości. Napisz bezpośrednio na office@sabuk.eu.', 500);
