<?php
declare(strict_types=1);

// No anunciar la versión de PHP en las respuestas.
header_remove('X-Powered-By');

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Solo acepta identificadores de sesión creados por el propio servidor.
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/** Escapa texto para HTML. */
function e(string|int|float|null $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Token anti-CSRF para el formulario. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/**
 * Apunta cuándo se ha mostrado el formulario. Un bot lo rellena y lo envía en menos
 * de un segundo; una persona tarda bastante más. contacto.php lo comprueba.
 */
function form_started(): void
{
    $_SESSION['form_ts'] = time();
}

/**
 * Email protegido frente a los robots que recogen direcciones de las webs.
 * En el HTML no aparece la dirección completa: el navegador la reconstruye con
 * JavaScript (assets/js/main.js). Sin JavaScript se lee «usuario (arroba) dominio».
 */
function email_link(string $email, string $class = ''): string
{
    [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return sprintf(
        '<a class="%s" href="index.php#contacto" data-mail-u="%s" data-mail-d="%s">%s<span class="mail-at"> (arroba) </span>%s</a>',
        e(trim("js-mail {$class}")),
        e(strrev($user)),
        e(strrev($domain)),
        e($user),
        e($domain)
    );
}

/** Ruta de un recurso con versión según la fecha de modificación (evita cachés viejas). */
function asset(string $path): string
{
    $file = __DIR__ . '/../' . $path;
    $v = is_file($file) ? filemtime($file) : time();
    return $path . '?v=' . $v;
}

/** <picture> con WebP y PNG/JPG de respaldo. */
function picture(string $name, string $fallbackExt, string $alt, string $class = '', string $loading = 'lazy', array $size = []): string
{
    $dims = $size ? sprintf(' width="%d" height="%d"', $size[0], $size[1]) : '';
    return sprintf(
        '<picture class="%s"><source srcset="%s" type="image/webp"><img src="%s" alt="%s" loading="%s" decoding="async"%s></picture>',
        e($class),
        e(asset("assets/img/{$name}.webp")),
        e(asset("assets/img/{$name}.{$fallbackExt}")),
        e($alt),
        e($loading),
        $dims
    );
}

/** Logo inline (SVG) para poder colorearlo con CSS. */
function inline_svg(string $file): string
{
    $path = __DIR__ . '/../assets/logo/' . basename($file);
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/** Nombre de la portada letra a letra (para la animación de entrada). Cada letra lleva su orden en --i. */
function hero_letters(string $word, int $start = 0): string
{
    $out = '';
    foreach (mb_str_split($word) as $n => $ch) {
        $out .= sprintf('<span class="hero__ch" style="--i:%d">%s</span>', $start + $n, e($ch));
    }
    return $out;
}
