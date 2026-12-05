<?php
/**
 * Filtros anti-spam del formulario de contacto. Ninguno pide nada al visitante
 * (no hay captcha): todo se comprueba en el servidor.
 */
declare(strict_types=1);

/** Segundos mínimos entre que se abre la página y se envía el formulario. */
const SPAM_MIN_SECONDS = 4;
/** Envíos permitidos desde una misma conexión: por hora y por día. */
const SPAM_MAX_PER_HOUR = 3;
const SPAM_MAX_PER_DAY  = 6;
/** Tope de mensajes al día entre todos los visitantes (protege el buzón ante un ataque). */
const SPAM_MAX_TOTAL_DAY = 40;

/** Quita caracteres de control (deja saltos de línea y tabuladores solo si se piden). */
function spam_clean(string $v, int $max, bool $multiline = false): string
{
    $v = str_replace("\r\n", "\n", $v);
    $v = $multiline
        ? preg_replace('/[^\P{C}\n\t]/u', '', $v)
        : preg_replace('/\p{C}+/u', ' ', $v);
    return mb_substr(trim((string) $v), 0, $max);
}

/** ¿Han tardado demasiado poco en rellenarlo? (señal clara de robot) */
function spam_too_fast(): bool
{
    $ts = (int) ($_SESSION['form_ts'] ?? 0);
    return $ts === 0 || time() - $ts < SPAM_MIN_SECONDS;
}

/** Cuenta enlaces en un texto. */
function spam_links(string $v): int
{
    return preg_match_all('~(https?://|www\.|\[url|<a\s|\b[a-z0-9-]+\.(ru|cn|xyz|top|online|site|click|shop|info)\b)~iu', $v);
}

/** ¿El texto está escrito sobre todo en alfabetos que nunca usa un club de aquí? */
function spam_foreign_script(string $v): bool
{
    $letters = preg_match_all('/\p{L}/u', $v);
    if ($letters < 20) {
        return false;
    }
    $foreign = preg_match_all('/[\p{Cyrillic}\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}\p{Thai}\p{Arabic}\p{Hebrew}\p{Devanagari}]/u', $v);
    return $foreign / $letters > 0.3;
}

/**
 * Revisa el contenido. Devuelve true si parece spam: enlaces en el nombre o en el club,
 * demasiados enlaces en el mensaje, código HTML o texto en otro alfabeto.
 */
function spam_content(string $nombre, string $club, string $mensaje): bool
{
    if (spam_links($nombre . ' ' . $club) > 0 || str_contains($nombre . $club, '@')) {
        return true;
    }
    if (spam_links($mensaje) > 2 || preg_match('~<\s*(a|script|iframe)\b|\[/?url~i', $mensaje)) {
        return true;
    }
    return spam_foreign_script($nombre . ' ' . $mensaje);
}

/**
 * Carpeta privada donde se guarda el registro de envíos. Va dentro de includes/,
 * que el .htaccess ya bloquea, y además lleva su propio .htaccess.
 * No se guardan IP: solo una huella cifrada que no permite saber quién era.
 */
function spam_store_dir(): ?string
{
    foreach ([__DIR__ . '/datos', sys_get_temp_dir() . '/javierfuente-web'] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            if (!is_file("$dir/.htaccess")) {
                @file_put_contents("$dir/.htaccess", "Require all denied\n");
            }
            return $dir;
        }
    }
    return null;
}

/** Huella de la conexión del visitante (no reversible). */
function spam_fingerprint(string $dir): string
{
    $saltFile = "$dir/sal.txt";
    $salt = is_file($saltFile) ? trim((string) file_get_contents($saltFile)) : '';
    if (strlen($salt) < 32) {
        $salt = bin2hex(random_bytes(32));
        @file_put_contents($saltFile, $salt);
        @chmod($saltFile, 0600);
    }
    return hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $salt);
}

/**
 * Comprueba los límites de envío y, si se pasa el filtro, anota el envío.
 * Devuelve: 'ok', 'limite' (demasiados envíos) o 'repetido' (mismo mensaje otra vez).
 * Si el servidor no deja guardar el registro, no bloquea a nadie.
 */
function spam_rate_check(string $mensaje, bool $record): string
{
    $dir = spam_store_dir();
    if ($dir === null) {
        error_log('[contacto] no se puede guardar el registro de envíos');
        return 'ok';
    }
    $fh = @fopen("$dir/envios.json", 'c+');
    if (!$fh) {
        return 'ok';
    }
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $log = json_decode($raw ?: '[]', true);
    $log = is_array($log) ? $log : [];

    $now = time();
    $me  = spam_fingerprint($dir);
    $msg = hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', $mensaje)));

    // Se olvida todo lo que tenga más de un día
    $log = array_values(array_filter($log, static fn($r) => is_array($r) && ($r['t'] ?? 0) > $now - 86400));

    $mine = array_filter($log, static fn($r) => ($r['ip'] ?? '') === $me);
    $hour = array_filter($mine, static fn($r) => $r['t'] > $now - 3600);

    $result = 'ok';
    if (array_filter($log, static fn($r) => ($r['m'] ?? '') === $msg)) {
        $result = 'repetido';
    } elseif (count($hour) >= SPAM_MAX_PER_HOUR || count($mine) >= SPAM_MAX_PER_DAY || count($log) >= SPAM_MAX_TOTAL_DAY) {
        $result = 'limite';
    } elseif ($record) {
        $log[] = ['t' => $now, 'ip' => $me, 'm' => $msg];
    }

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($log));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}
