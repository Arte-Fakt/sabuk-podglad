<?php
/**
 * SABUK – obsługa formularza kontaktowego.
 * Adres odbiorcy, nadawcy i dane skrzynki NIE są zapisane w tym pliku: wczytuje je kontakt-config.php,
 * który tworzy automatycznie wysyłka z GitHuba (sekrety FORM_TO, FORM_FROM, SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS).
 * Gdy są dane SMTP, wiadomość wysyłana jest z logowaniem do skrzynki (biblioteka PHPMailer w lib/phpmailer).
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');

// Wersja angielska formularza wysyła pole lang=en – wtedy komunikaty są po angielsku
$jezyk = (($_POST['lang'] ?? '') === 'en') ? 'en' : 'pl';
const KOMUNIKATY_EN = [
    'Nieprawidłowe żądanie.' => 'Invalid request.',
    'Formularz nie jest jeszcze skonfigurowany. Napisz bezpośrednio na office@sabuk.eu.' => 'The form is not configured yet. Please write directly to office@sabuk.eu.',
    'Dziękujemy! Wiadomość została wysłana.' => 'Thank you! Your message has been sent.',
    'Podaj poprawny adres e-mail.' => 'Please enter a valid e-mail address.',
    'Napisz kilka słów wiadomości.' => 'Please write a few words in your message.',
    'Wiadomość jest za długa (maks. 5000 znaków).' => 'Your message is too long (max. 5000 characters).',
    'Zaznacz zgodę na przetwarzanie danych.' => 'Please tick the consent to data processing.',
    'Odczekaj chwilę przed wysłaniem kolejnej wiadomości.' => 'Please wait a moment before sending another message.',
    'Dziękujemy! Wiadomość została wysłana. Odpowiemy najszybciej, jak to możliwe.' => 'Thank you! Your message has been sent. We will reply as soon as possible.',
    'Nie udało się wysłać wiadomości. Napisz bezpośrednio na office@sabuk.eu.' => 'Your message could not be sent. Please write directly to office@sabuk.eu.',
];

function odpowiedz(bool $ok, string $wiadomosc, int $kod = 200): void {
    global $jezyk;
    if ($jezyk === 'en' && isset(KOMUNIKATY_EN[$wiadomosc])) { $wiadomosc = KOMUNIKATY_EN[$wiadomosc]; }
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
$smtp = [
    'host' => is_array($konfiguracja) ? trim((string)($konfiguracja['smtp_host'] ?? '')) : '',
    'port' => is_array($konfiguracja) ? (int)($konfiguracja['smtp_port'] ?? 465) : 465,
    'user' => is_array($konfiguracja) ? trim((string)($konfiguracja['smtp_user'] ?? '')) : '',
    'pass' => is_array($konfiguracja) ? (string)($konfiguracja['smtp_pass'] ?? '') : '',
];
// przy wysyłce przez SMTP nadawcą musi być skrzynka, do której się logujemy
if ($smtp['host'] !== '' && $smtp['user'] !== '') { $od = $smtp['user']; }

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

$temat = 'Zapytanie ze strony sabuk.eu' . ($jezyk === 'en' ? ' (wersja EN)' : '');
$cialo = "Nowe zapytanie z formularza na stronie sabuk.eu" . ($jezyk === 'en' ? ' – wersja angielska strony' : '') . "\n\n"
       . "E-mail nadawcy: {$email}\n"
       . 'Strona www: ' . ($www !== '' ? $www : '(nie podano)') . "\n"
       . "Wysłano ze strony: {$strona}\n"
       . 'Data: ' . date('Y-m-d H:i') . "\n\n"
       . "Wiadomość:\n{$tresc}\n\n"
       . "---\nAby odpowiedzieć, kliknij „Odpowiedz” – wiadomość trafi na adres {$email}.\n";

$wyslano = false;
if ($smtp['host'] !== '' && $smtp['user'] !== '') {
    // Wysyłka z logowaniem do skrzynki (SMTP) – wymagana, gdy odbiorca jest w tej samej domenie
    require __DIR__ . '/lib/phpmailer/Exception.php';
    require __DIR__ . '/lib/phpmailer/PHPMailer.php';
    require __DIR__ . '/lib/phpmailer/SMTP.php';
    $poczta = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $poczta->isSMTP();
        $poczta->Host       = $smtp['host'];
        $poczta->Port       = $smtp['port'];
        $poczta->SMTPAuth   = true;
        $poczta->Username   = $smtp['user'];
        $poczta->Password   = $smtp['pass'];
        $poczta->SMTPSecure = $smtp['port'] === 465 ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $poczta->Timeout    = 20;
        $poczta->CharSet    = 'UTF-8';
        $poczta->setFrom($od, 'SABUK – formularz');
        $poczta->addAddress($do);
        $poczta->addReplyTo($email);
        $poczta->Subject = $temat;
        $poczta->Body    = $cialo;
        $poczta->send();
        $wyslano = true;
    } catch (\Throwable $e) {
        error_log('SABUK formularz – błąd SMTP: ' . $poczta->ErrorInfo);
        $wyslano = false;
    }
} else {
    // Wysyłka przez funkcję mail() serwera (bez logowania)
    $naglowki = implode("\r\n", [
        'From: =?UTF-8?B?' . base64_encode('SABUK – formularz') . '?= <' . $od . '>',
        'Reply-To: ' . $email,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ]);
    $tematZakodowany = '=?UTF-8?B?' . base64_encode($temat) . '?=';
    $wyslano = @mail($do, $tematZakodowany, $cialo, $naglowki, '-f' . $od);
    if (!$wyslano) {
        $wyslano = @mail($do, $tematZakodowany, $cialo, $naglowki);
    }
}

if ($wyslano) {
    odpowiedz(true, 'Dziękujemy! Wiadomość została wysłana. Odpowiemy najszybciej, jak to możliwe.');
}
odpowiedz(false, 'Nie udało się wysłać wiadomości. Napisz bezpośrednio na office@sabuk.eu.', 500);
