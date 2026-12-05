<?php
declare(strict_types=1);
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/antispam.php';
$cfg = require __DIR__ . '/config.php';

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function respond(bool $ok, string $code, string $message, bool $json): never
{
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Location: index.php?' . ($ok ? 'enviado=1' : 'error=' . urlencode($code)) . '#contacto', true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: index.php#contacto', true, 303);
    exit;
}

// 1. Token de la sesión (evita envíos desde otras webs)
if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
    respond(false, 'token', 'La página ha caducado. Recarga e inténtalo otra vez.', $wantsJson);
}

// A los robots se les responde como si todo hubiera ido bien, pero no se envía nada:
// así no saben qué les ha delatado y no aprenden a esquivarlo.
$fakeOk = static fn() => respond(true, '', 'Mensaje enviado. Javier te responderá lo antes posible.', $wantsJson);

// 2. Trampa para bots: un campo invisible que una persona nunca rellena
if (!empty($_POST['web'])) {
    $fakeOk();
}

// 3. Comprobación de tiempo: nadie escribe un mensaje en menos de unos segundos
if (spam_too_fast()) {
    $fakeOk();
}

// 4. Validación y limpieza de cada campo (sin saltos de línea donde no tocan)
$nombre  = spam_clean((string) ($_POST['nombre'] ?? ''), 80);
$club    = spam_clean((string) ($_POST['club'] ?? ''), 120);
$email   = spam_clean((string) ($_POST['email'] ?? ''), 120);
$mensaje = spam_clean((string) ($_POST['mensaje'] ?? ''), 3000, true);
$privacy = !empty($_POST['privacidad']);

if ($nombre === '' || mb_strlen($mensaje) < 10 || !$privacy || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, 'campos', 'Revisa los campos: nombre, email válido, mensaje y la casilla de privacidad son obligatorios.', $wantsJson);
}

// 5. Contenido típico de spam: enlaces en el nombre, muchos enlaces, HTML, otros alfabetos
if (spam_content($nombre, $club, $mensaje)) {
    $fakeOk();
}

// 6. Límite de envíos por conexión y mensajes repetidos
$rate = spam_rate_check($mensaje, true);
if ($rate === 'repetido') {
    $fakeOk();
}
if ($rate === 'limite') {
    respond(false, 'limite', 'Has enviado varios mensajes seguidos. Prueba más tarde o escribe directamente al email.', $wantsJson);
}

// 7. Envío
$subject = '=?UTF-8?B?' . base64_encode("Contacto web: {$nombre}" . ($club ? " ({$club})" : '')) . '?=';
$body = "Nuevo mensaje desde la web\n\n"
      . "Nombre: {$nombre}\n"
      . "Club o escuela: " . ($club ?: '—') . "\n"
      . "Email: {$email}\n"
      . "Fecha: " . date('d/m/Y H:i') . "\n\n"
      . "Mensaje:\n{$mensaje}\n";

$headers = implode("\r\n", [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'From: Web Javier Fuente <' . $cfg['mail_from'] . '>',
    'Reply-To: ' . $email,
]);

$ok = @mail($cfg['contact_to'], $subject, $body, $headers, '-f' . $cfg['mail_from']);

if (!$ok) {
    error_log('[contacto] mail() ha fallado');
    respond(false, 'envio', 'No se ha podido enviar ahora mismo. Prueba de nuevo o escribe directamente al email.', $wantsJson);
}

respond(true, '', 'Mensaje enviado. Javier te responderá lo antes posible.', $wantsJson);
