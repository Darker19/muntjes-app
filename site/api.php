<?php
/*
 * Muntjes-app — API voor de ouder-app en de kind-tablets.
 *
 * Alle gezinsgegevens (kinderen, klusjes, beloningen, geschiedenis, timers) staan als één
 * JSON-document in SQLite, met een versienummer. Wie opslaat met een oude versie krijgt 409
 * en de nieuwste versie terug; de app voert zijn wijziging dan opnieuw uit.
 *
 * Gebruikers: elk met een eigen pincode (die is uniek, dus inloggen gaat met alleen de pincode).
 *   - ouder:   mag alles;
 *   - familie: klusjes melden, muntjes geven (met berichtje), aanvragen goedkeuren/afwijzen, timers.
 * Tablet: apparaat-sleutel (header X-Apparaat), eenmalig gekoppeld door een ouder.
 *         Een tablet mag alleen aanvragen/meldingen voor zijn eigen kind toevoegen of intrekken.
 * Widget: de Android-widget heeft een eigen sleutel (header X-Widget) die alleen het saldo
 *         van één kind mag lezen. Na een wijziging stuurt de server een pushbericht (Firebase).
 * Meldingen: telefoons van ouders/familie kunnen zich aanmelden voor Web Push ("Tijd is om").
 *         timers.php (apart proces op de server) laadt dit bestand zonder te antwoorden.
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Amsterdam');   // weken en dagen zoals in de app

const DB_FILE      = __DIR__ . '/data/muntjes.sqlite';
const MAX_FOUTEN   = 5;        // na zoveel foute pincodes...
const LOCK_SECONDS = 900;      // ...15 minuten wachten
const MAX_FOUTEN_TOTAAL = 15;  // zoveel foute pincodes van alle adressen samen binnen een uur...
const TOTAAL_VENSTER    = 3600;
const TOTAAL_SLOT       = 3600; // ...zet nieuwe logins een uur op slot (tablets en ingelogde ouders werken door)
const MAX_PIN_WIJZIGEN  = 5;   // zo vaak per uur mag iemand proberen zijn pincode te wijzigen
const BEKEND_DAGEN = 400;      // zo lang herkent de server een telefoon waarop goed is ingelogd (max. van Chrome)
const SESSIE_DAGEN = 30;       // zo lang blijft een ouder ingelogd
const MAX_BYTES    = 2000000;  // grootste toegestane opslag-verzoek

$lifetime = SESSIE_DAGEN * 86400;
ini_set('session.gc_maxlifetime', (string)$lifetime);
if (!is_dir(__DIR__ . '/data/sessions')) @mkdir(__DIR__ . '/data/sessions', 0750, true);
ini_set('session.save_path', __DIR__ . '/data/sessions');
define('MUNTJES', true);
require __DIR__ . '/webpush.php';
$cli = defined('MUNTJES_CLI');

if (!$cli) {
session_name('muntjes');
session_set_cookie_params([
    'lifetime' => $lifetime,
    'path'     => dirname($_SERVER['SCRIPT_NAME']) ?: '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
// Alleen een sessie als die er al is (cookie). Een nieuwe komt pas na een goede pincode (sessie_nodig).
// Anders zou elk verzoek van een widget of tablet een leeg sessiebestand op de server achterlaten.
if (isset($_COOKIE[session_name()])) session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
}

$transactie = false;

function sessie_nodig(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
}
function out(array $data, int $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400) {
    global $db, $transactie;
    if ($transactie) { $db->exec('ROLLBACK'); $transactie = false; }
    // Geweigerd? Reden in de serverlog (docker logs), zonder gegevens van het gezin.
    if ($code === 403) error_log('muntjes ' . $code . ' ' . preg_replace('/[^a-z_]/', '', (string)($_GET['actie'] ?? '')) . ': ' . $msg);
    out(['fout' => $msg], $code);
}

/* ---- database ---- */
try {
    if (!is_dir(dirname(DB_FILE))) mkdir(dirname(DB_FILE), 0750, true);
    $db = new PDO('sqlite:' . DB_FILE);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // Wacht tot 5 s als een ander verzoek aan het schrijven is. Let op: SQLite wacht NIET als deze
    // verbinding nog een open leesopdracht heeft (fetch() van één rij laat die open) en dan wil schrijven;
    // dan meteen "database is locked". Daarom na zo'n fetch eerst $st->closeCursor() vóór een schrijfactie.
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS staat (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        versie INTEGER NOT NULL,
        data TEXT NOT NULL,
        bijgewerkt INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS instellingen (sleutel TEXT PRIMARY KEY, waarde TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS apparaten (
        id INTEGER PRIMARY KEY,
        token_hash TEXT NOT NULL UNIQUE,
        kid TEXT NOT NULL,
        aangemaakt INTEGER NOT NULL,
        laatst INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS fouten (ip TEXT PRIMARY KEY, aantal INTEGER NOT NULL, tot INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS widgets (
        id INTEGER PRIMARY KEY,
        token_hash TEXT NOT NULL UNIQUE,
        kid TEXT NOT NULL,
        fcm TEXT,
        aangemaakt INTEGER NOT NULL,
        laatst INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS kaartjes (hash TEXT PRIMARY KEY, tot INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS gebruikers (
        id INTEGER PRIMARY KEY,
        naam TEXT NOT NULL,
        rol TEXT NOT NULL CHECK (rol IN (\'ouder\', \'familie\')),
        pin_hash TEXT NOT NULL,
        aangemaakt INTEGER NOT NULL
    )');
    // Regels die uit de geschiedenis verdwijnen (samengevoegd of met een kind verwijderd) blijven hier bewaard.
    $db->exec('CREATE TABLE IF NOT EXISTS archief (
        id INTEGER PRIMARY KEY,
        tx TEXT NOT NULL,
        weg INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS push (
        id INTEGER PRIMARY KEY,
        gebruiker INTEGER NOT NULL,
        endpoint TEXT NOT NULL UNIQUE,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        aangemaakt INTEGER NOT NULL,
        laatst INTEGER NOT NULL DEFAULT 0
    )');
    // Berichtjes tussen een kind (tablet) en papa en mama. Blijven in de app (geen mail); de ouders krijgen een pushmelding.
    $db->exec('CREATE TABLE IF NOT EXISTS berichten (
        id INTEGER PRIMARY KEY,
        kid TEXT NOT NULL,
        van TEXT NOT NULL CHECK (van IN (\'kind\', \'ouder\')),
        naam TEXT NOT NULL,
        tekst TEXT NOT NULL,
        ts INTEGER NOT NULL,
        gelezen INTEGER NOT NULL DEFAULT 0
    )');
    // Kladblok van een kind: de blaadjes als JSON, zodat ze niet weg zijn als de tablet-opslag leeg raakt.
    $db->exec('CREATE TABLE IF NOT EXISTS kladblok (
        kid TEXT PRIMARY KEY,
        data TEXT NOT NULL,
        ts INTEGER NOT NULL
    )');
} catch (Throwable $e) {
    fail('De database werkt niet op deze server. Controleer of PHP de map data/ mag beschrijven en of SQLite aan staat.', 500);
}

function instelling(string $sleutel): ?string {
    global $db;
    $st = $db->prepare('SELECT waarde FROM instellingen WHERE sleutel = ?');
    $st->execute([$sleutel]);
    $w = $st->fetchColumn();
    return $w === false ? null : (string)$w;
}
function zet_instelling(string $sleutel, string $waarde): void {
    global $db;
    $db->prepare('INSERT INTO instellingen (sleutel, waarde) VALUES (?, ?)
                  ON CONFLICT(sleutel) DO UPDATE SET waarde = excluded.waarde')->execute([$sleutel, $waarde]);
}

// Eerste keer: gebruiker "Papa" (ouder) met de oude gedeelde pincode, of anders de startpincode uit .env.
if ((int)$db->query('SELECT COUNT(*) FROM gebruikers')->fetchColumn() === 0) {
    $hash = instelling('pin_hash');
    $start = (string)getenv('START_PIN');
    if ($hash === null && preg_match('/^\d{4,8}$/', $start)) $hash = password_hash($start, PASSWORD_DEFAULT);
    if ($hash !== null) {
        $db->prepare('INSERT INTO gebruikers (naam, rol, pin_hash, aangemaakt) VALUES (?, ?, ?, ?)')->execute(['Papa', 'ouder', $hash, time()]);
    }
}

/* ---- invoer ---- */
$actie = $_GET['actie'] ?? '';
$raw = '';
$in = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Alleen JSON accepteren: dat kan een andere website niet stiekem namens jou versturen.
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('Verkeerd soort verzoek.', 415);
    $raw = (string)file_get_contents('php://input', false, null, 0, MAX_BYTES + 1);
    if (strlen($raw) > MAX_BYTES) fail('Te veel gegevens in één keer.', 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) $in = [];
}
function need_post(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Gebruik POST.', 405);
}

/* ---- wie is dit? ---- */
function wie(): ?array {
    global $db;
    if (!empty($_SESSION['gebruiker'])) {
        $st = $db->prepare('SELECT id, naam, rol FROM gebruikers WHERE id = ?');
        $st->execute([(int)$_SESSION['gebruiker']]);
        $g = $st->fetch();
        if ($g) return ['rol' => $g['rol'], 'naam' => $g['naam'], 'id' => (int)$g['id']];
    }
    $token = $_SERVER['HTTP_X_APPARAAT'] ?? '';
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        $st = $db->prepare('SELECT id, kid, laatst FROM apparaten WHERE token_hash = ?');
        $st->execute([hash('sha256', $token)]);
        $a = $st->fetch();
        $st->closeCursor();   // anders wacht de UPDATE hieronder niet op een ander verzoek (zie busy_timeout)
        if ($a) {
            if ((int)$a['laatst'] < time() - 60) {
                // Alleen bijhouden wanneer de tablet er was: lukt het toch niet, dan de volgende keer
                // in plaats van een fout (2 dec: zes keer "database is locked" hier).
                try {
                    $db->prepare('UPDATE apparaten SET laatst = ? WHERE id = ?')->execute([time(), $a['id']]);
                } catch (PDOException $e) { /* volgende keer */ }
            }
            return ['rol' => 'kind', 'kid' => (string)$a['kid']];
        }
    }
    return null;
}
function need_ouder(): array {
    $w = wie();
    if (!$w) fail('Log eerst in.', 401);
    if ($w['rol'] !== 'ouder') fail('Dit mag alleen papa of mama.', 403);
    return $w;
}
function need_volwassene(): array {
    $w = wie();
    if (!$w || !in_array($w['rol'], ['ouder', 'familie'], true)) fail('Log eerst in.', 401);
    return $w;
}

/* ---- pincode met slot na te veel fouten: per adres, en voor alle adressen samen ---- */

// Eén aansluiting met IPv6 heeft een heel blok adressen (/64); dat telt als één adres.
function slot_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
    if (!str_contains($ip, ':')) return $ip;
    $bin = @inet_pton($ip);
    return $bin === false ? $ip : bin2hex(substr($bin, 0, 8)) . '::/64';
}
function totaal_stand(): array {
    $v = json_decode((string)instelling('pin_totaal'), true);
    return is_array($v) ? $v + ['aantal' => 0, 'start' => 0, 'tot' => 0] : ['aantal' => 0, 'start' => 0, 'tot' => 0];
}
function minuten(int $tot): string {
    $min = (int)ceil(($tot - time()) / 60);
    return $min . ($min === 1 ? ' minuut' : ' minuten');
}
function slot_controleren(bool $ookTotaal = true): void {
    global $db;
    $st = $db->prepare('SELECT tot FROM fouten WHERE ip = ?');
    $st->execute([slot_ip()]);
    $tot = (int)$st->fetchColumn();
    if ($tot > time()) {
        fail('Te vaak een verkeerde pincode. Probeer het over ' . minuten($tot) . ' opnieuw.', 429);
    }
    $totaal = (int)totaal_stand()['tot'];
    if ($ookTotaal && $totaal > time()) {
        fail('Er is te vaak een verkeerde pincode geprobeerd. Inloggen op een nieuw apparaat kan over ' . minuten($totaal) . ' weer.', 429);
    }
}
// Telt een fout mee voor alle adressen samen. Een geslaagde login zet deze teller niet terug.
function totaal_fout(): void {
    global $db;
    $nu = time();
    $db->exec('BEGIN IMMEDIATE');
    $t = totaal_stand();
    if ($nu - (int)$t['start'] >= TOTAAL_VENSTER) $t = ['aantal' => 0, 'start' => $nu, 'tot' => $t['tot']];
    $t['aantal'] = (int)$t['aantal'] + 1;
    $opSlot = $t['aantal'] >= MAX_FOUTEN_TOTAAL;
    if ($opSlot) $t = ['aantal' => 0, 'start' => $nu, 'tot' => $nu + TOTAAL_SLOT];
    zet_instelling('pin_totaal', json_encode($t));
    $db->exec('COMMIT');
    if (!$opSlot) return;
    // Een poging om binnen te komen wil je weten: de ouders krijgen een melding.
    error_log('muntjes: te veel foute pincodes, nieuwe logins op slot');
    register_shutdown_function(function () use ($db) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try {
            $ouders = array_map('intval', $db->query("SELECT id FROM gebruikers WHERE rol = 'ouder'")->fetchAll(PDO::FETCH_COLUMN));
            push_naar($ouders, ['titel' => 'Muntjes: veel foute pincodes', 'tekst' => 'Inloggen op nieuwe apparaten staat een uur op slot (jullie eigen telefoons werken gewoon). Was jij dit niet? Wijzig dan je pincode.', 'tag' => 'pinslot']);
        } catch (Throwable $e) { error_log('muntjes pinslot-push: ' . $e->getMessage()); }
    });
}
function slot_fout(): void {
    global $db;
    $ip = slot_ip();
    $st = $db->prepare('SELECT aantal, tot FROM fouten WHERE ip = ?');
    $st->execute([$ip]);
    $f = $st->fetch() ?: ['aantal' => 0, 'tot' => 0];
    $st->closeCursor();
    $aantal = (int)$f['tot'] > 0 ? 1 : (int)$f['aantal'] + 1;   // na een verlopen slot opnieuw tellen
    $tot = $aantal >= MAX_FOUTEN ? time() + LOCK_SECONDS : 0;
    $db->prepare('INSERT INTO fouten (ip, aantal, tot) VALUES (?, ?, ?)
                  ON CONFLICT(ip) DO UPDATE SET aantal = excluded.aantal, tot = excluded.tot')->execute([$ip, $aantal, $tot]);
    totaal_fout();
    fail($tot ? 'Te vaak een verkeerde pincode. Probeer het over 15 minuten opnieuw.' : 'Verkeerde pincode.', $tot ? 429 : 403);
}
function slot_ok(): void {
    global $db;
    $db->prepare('DELETE FROM fouten WHERE ip = ?')->execute([slot_ip()]);
}
// Pincodes zijn uniek, dus "al in gebruik" verraadt andermans pincode. Daarom een limiet per persoon,
// die niet terugspringt als het wijzigen lukt.
function wijzig_limiet(int $gebruiker): void {
    global $db;
    $sleutel = 'wijzig:' . $gebruiker;
    $st = $db->prepare('SELECT aantal, tot FROM fouten WHERE ip = ?');
    $st->execute([$sleutel]);
    $f = $st->fetch() ?: ['aantal' => 0, 'tot' => 0];
    $st->closeCursor();
    $nu = time();
    if ((int)$f['tot'] <= $nu) $f = ['aantal' => 0, 'tot' => $nu + 3600];
    if ((int)$f['aantal'] >= MAX_PIN_WIJZIGEN) fail('Je hebt te vaak geprobeerd je pincode te wijzigen. Probeer het over ' . minuten((int)$f['tot']) . ' opnieuw.', 429);
    $db->prepare('INSERT INTO fouten (ip, aantal, tot) VALUES (?, ?, ?)
                  ON CONFLICT(ip) DO UPDATE SET aantal = excluded.aantal, tot = excluded.tot')->execute([$sleutel, (int)$f['aantal'] + 1, (int)$f['tot']]);
}

// Bekend apparaat: een telefoon waarop al eens goed is ingelogd krijgt een ondertekende cookie.
// Zo'n telefoon kan ook inloggen als het slot voor alle adressen samen dicht is; iemand van buiten
// kan de familie dus niet buitensluiten. Het slot per adres geldt wel gewoon.
// De handtekening hoort bij de huidige pincode: pincode wijzigen maakt oude cookies ongeldig.
function bekend_handtekening(int $id, int $ts, string $pinHash): string {
    $geheim = instelling('bekend_geheim');
    if ($geheim === null) { $geheim = bin2hex(random_bytes(32)); zet_instelling('bekend_geheim', $geheim); }
    return hash_hmac('sha256', "bekend:$id:$ts:$pinHash", $geheim);
}
function pin_hash_van(int $id): ?string {
    global $db;
    $st = $db->prepare('SELECT pin_hash FROM gebruikers WHERE id = ?');
    $st->execute([$id]);
    $h = $st->fetchColumn();
    return $h === false ? null : (string)$h;
}
function bekend_apparaat(): bool {
    if (!preg_match('/^(\d{1,9})\.(\d{1,12})\.([a-f0-9]{64})$/', (string)($_COOKIE['muntjes_bekend'] ?? ''), $m)) return false;
    [, $id, $ts, $sig] = $m;
    if ((int)$ts < time() - BEKEND_DAGEN * 86400) return false;
    $h = pin_hash_van((int)$id);
    return $h !== null && hash_equals(bekend_handtekening((int)$id, (int)$ts, $h), $sig);
}
function bekend_zetten(int $id): void {
    $h = pin_hash_van($id);
    if ($h === null || headers_sent()) return;
    $ts = time();
    $c = session_get_cookie_params();
    setcookie('muntjes_bekend', "$id.$ts." . bekend_handtekening($id, $ts, $h), [
        'expires' => $ts + BEKEND_DAGEN * 86400, 'path' => $c['path'], 'secure' => $c['secure'], 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

// Zoekt de gebruiker bij deze pincode (pincodes zijn uniek).
function gebruiker_met_pin(string $pin): array {
    global $db;
    slot_controleren(!bekend_apparaat());
    $alle = $db->query('SELECT id, naam, rol, pin_hash FROM gebruikers')->fetchAll();
    if (!$alle) fail('Er is nog geen gebruiker ingesteld op de server.', 503);
    if (preg_match('/^\d{4,8}$/', $pin)) {
        foreach ($alle as $g) {
            if (password_verify($pin, $g['pin_hash'])) { slot_ok(); return $g; }
        }
    }
    slot_fout();
}

function pin_in_gebruik(string $pin, int $behalve = 0): bool {
    global $db;
    foreach ($db->query('SELECT id, pin_hash FROM gebruikers')->fetchAll() as $g) {
        if ((int)$g['id'] !== $behalve && password_verify($pin, $g['pin_hash'])) return true;
    }
    return false;
}

/* ---- gegevens ---- */
// Staan berichtjes aan voor dit kind? (instelling per kind, alleen ouders kunnen die wijzigen)
function berichten_aan(string $kid): bool {
    $s = lees_staat();
    foreach ($s ? json_decode($s['data'], true)['kids'] ?? [] : [] as $k) if (($k['id'] ?? '') === $kid) return !empty($k['berichten']);
    return false;
}
// Staat het kladblok aan voor dit kind?
function kladblok_aan(string $kid): bool {
    $s = lees_staat();
    foreach ($s ? json_decode($s['data'], true)['kids'] ?? [] : [] as $k) if (($k['id'] ?? '') === $kid) return !empty($k['kladblok']);
    return false;
}
function lees_staat(): ?array {
    global $db;
    $s = $db->query('SELECT versie, data FROM staat WHERE id = 1')->fetch();
    return $s ?: null;
}
function stuur_staat(?array $s, int $code = 200): void {
    http_response_code($code);
    // Het document gaat ongewijzigd terug, zodat lege objecten ({}) geen lijsten ([]) worden.
    echo '{"versie":' . ($s ? (int)$s['versie'] : 0) . ',"data":' . ($s ? $s['data'] : 'null') . '}';
    exit;
}

// Vergelijken zonder dat de volgorde van sleutels uitmaakt.
function canon($v) {
    if (!is_array($v)) return $v;
    if (!array_is_list($v)) ksort($v);
    return array_map('canon', $v);
}
function gelijk($a, $b): bool {
    return json_encode(canon($a)) === json_encode(canon($b));
}

// Welke controle een tablet weigert, voor de serverlog (alleen namen en id's, geen inhoud).
function waarom(string $wat, string $msg): string {
    error_log('muntjes tablet geweigerd: ' . preg_replace('/[^\w .:-]/u', '', $wat));
    return $msg;
}

// Wat mag een tablet veranderen? Alleen voor zijn eigen kind: een aanvraag of melding toevoegen,
// een eigen openstaande aanvraag intrekken, een eigen regel als "gezien" markeren, of de
// klaarstaande timer van een eigen spelletje-beloning starten (bij "Speel nu").
function kind_fout(array $oud, array $nieuw, string $kid): ?string {
    $nee = 'Dit mag alleen papa of mama aanpassen.';
    foreach (array_unique(array_merge(array_keys($oud), array_keys($nieuw))) as $k) {
        if ($k === 'tx' || $k === 'nextId' || $k === 'focus' || $k === 'timers') continue;
        if (!gelijk($oud[$k] ?? null, $nieuw[$k] ?? null)) return waarom('sleutel '.$k, $nee);
    }
    $to = array_values(is_array($oud['timers'] ?? null) ? $oud['timers'] : []);
    $tn = array_values(is_array($nieuw['timers'] ?? null) ? $nieuw['timers'] : []);
    if (count($to) !== count($tn)) return waarom('aantal timers', $nee);
    $belSpel = array_column($oud['beloningen'] ?? [], null, 'id');
    foreach ($to as $i => $t) {
        if (gelijk($t, $tn[$i])) continue;
        $a = $t;
        $b = $tn[$i];
        unset($a['status'], $a['eind'], $b['status'], $b['eind']);
        $nuMs = time() * 1000;
        $eind = $tn[$i]['eind'] ?? null;
        $spel = (string)($belSpel[(string)($t['ref'] ?? '')]['spel'] ?? '');
        if (!gelijk($a, $b) || ($t['kid'] ?? '') !== $kid || ($t['status'] ?? '') !== 'wacht' || $spel === ''
            || ($tn[$i]['status'] ?? '') !== 'loopt' || !is_numeric($eind)
            || $eind < $nuMs - 600000 || $eind > $nuMs + ((float)($t['rest'] ?? 0) + 600) * 1000) return waarom('timer '.($t['id'] ?? '?'), $nee);
    }
    if ((int)($nieuw['nextId'] ?? 0) < (int)($oud['nextId'] ?? 0)) return waarom('nextId', $nee);

    // Weekfocus: alleen die van het eigen kind, met bestaande taken en niet meer dan toegestaan.
    $fo = is_array($oud['focus'] ?? null) ? $oud['focus'] : [];
    $fn = is_array($nieuw['focus'] ?? null) ? $nieuw['focus'] : [];
    foreach (array_unique(array_merge(array_keys($fo), array_keys($fn))) as $k) {
        if ((string)$k !== $kid && !gelijk($fo[$k] ?? null, $fn[$k] ?? null)) return waarom('focus ander kind', $nee);
    }
    // Alleen controleren als de tablet de weekkeuze echt verandert (anders kan een oude keuze,
    // bijv. van voor een lagere "max. taken", elk verzoek van de tablet blokkeren).
    if (isset($fn[$kid]) && !gelijk($fo[$kid] ?? null, $fn[$kid])) {
        $ids = $fn[$kid]['ids'] ?? null;
        $week = $fn[$kid]['week'] ?? null;
        // Alleen taken die voor dit kind aan staan.
        $takenIds = array_column(taken_voor($oud, $kid), 'id');
        if (!is_array($ids)) return waarom('focus ids', $nee);
        // Vastgezette taken tellen mee voor het maximum; het kind kiest alleen de rest.
        $vast = [];
        foreach ($oud['kids'] ?? [] as $kk) if (($kk['id'] ?? '') === $kid) $vast = array_values(array_intersect(is_array($kk['vast'] ?? null) ? $kk['vast'] : [], $takenIds));
        $zelf = array_diff($ids, $vast);
        $ruimte = max(0, (((int)($oud['maxFocus'] ?? 0) ?: 3)) - count($vast));
        if (count($zelf) > $ruimte && count($zelf) > count(array_diff($fo[$kid]['ids'] ?? [], $vast))) return waarom('focus te veel ' . count($zelf), $nee);
        if (!is_numeric($week) || floor((float)$week) != $week) return waarom('focus week ' . gettype($week), $nee);
        foreach ($ids as $id) if (!in_array($id, $takenIds, true)) return waarom('focus taak '.$id, $nee);
    }

    $o = [];
    foreach ($oud['tx'] ?? [] as $t) if (is_array($t) && isset($t['id'])) $o[(string)$t['id']] = $t;
    $n = [];
    foreach ($nieuw['tx'] ?? [] as $t) {
        if (!is_array($t) || !isset($t['id'])) return waarom('tx zonder id', $nee);
        $n[(string)$t['id']] = $t;
    }
    $eigenOpen = fn(array $t): bool => ($t['kid'] ?? '') === $kid && ($t['bron'] ?? '') === 'kind' && ($t['status'] ?? '') === 'aangevraagd';

    foreach ($o as $id => $t) {
        if (!isset($n[$id])) {
            if (!$eigenOpen($t)) return waarom('tx weg '.$id, $nee);
            continue;
        }
        if (gelijk($t, $n[$id])) continue;
        $a = $t;
        $b = $n[$id];
        unset($a['gezien'], $b['gezien']);
        if (!gelijk($a, $b) || ($t['kid'] ?? '') !== $kid || ($n[$id]['gezien'] ?? false) !== true) return waarom('tx gewijzigd '.$id, $nee);
    }

    $klusjes = array_column(klusjes_voor($oud, $kid), null, 'id');
    $beloningen = array_column($oud['beloningen'] ?? [], null, 'id');
    $taken = array_column(taken_voor($oud, $kid), null, 'id');
    foreach ($n as $id => $t) {
        if (isset($o[$id])) continue;
        if (!$eigenOpen($t)) return waarom('nieuwe tx niet eigen '.$id, $nee);
        $ref = (string)($t['ref'] ?? '');
        $bedrag = $t['amount'] ?? null;
        if (($t['type'] ?? '') === 'klus') {
            if (!isset($klusjes[$ref]) || $bedrag !== $klusjes[$ref]['waarde']) return 'Onbekend klusje.';
        } elseif (($t['type'] ?? '') === 'ster') {
            if (!isset($taken[$ref]) || $bedrag !== 0) return 'Onbekende taak.';
        } elseif (($t['type'] ?? '') === 'beloning') {
            if (!isset($beloningen[$ref]) || $bedrag !== -$beloningen[$ref]['kosten']) return 'Onbekende beloning.';
        } else {
            return waarom('nieuwe tx type '.($t['type'] ?? '?'), $nee);
        }
        if (($t['msg'] ?? '') !== '' || !is_string($t['label'] ?? null) || mb_strlen($t['label']) > 60) return waarom('nieuwe tx label/msg '.$id, $nee);
    }
    return null;
}

// Wat mag familie (opa, oma, oppas) veranderen? Klusjes melden en muntjes geven (met berichtje),
// aanvragen goedkeuren of afwijzen, en timers bedienen. Kaarten, kinderen en instellingen niet.
function familie_fout(array $oud, array $nieuw, string $naam): ?string {
    $nee = 'Dit mag alleen papa of mama aanpassen.';
    foreach (array_unique(array_merge(array_keys($oud), array_keys($nieuw))) as $k) {
        if (in_array($k, ['tx', 'timers', 'nextId'], true)) continue;
        if (!gelijk($oud[$k] ?? null, $nieuw[$k] ?? null)) return $nee;
    }
    if ((int)($nieuw['nextId'] ?? 0) < (int)($oud['nextId'] ?? 0)) return $nee;

    $o = [];
    foreach ($oud['tx'] ?? [] as $t) if (is_array($t) && isset($t['id'])) $o[(string)$t['id']] = $t;
    $n = [];
    foreach ($nieuw['tx'] ?? [] as $t) {
        if (!is_array($t) || !isset($t['id'])) return $nee;
        $n[(string)$t['id']] = $t;
    }
    foreach ($o as $id => $t) {
        if (!isset($n[$id])) return $nee;
        if (gelijk($t, $n[$id])) continue;
        // Alleen een openstaande aanvraag (of gemelde ster) goedkeuren of afwijzen
        $a = $t;
        $b = $n[$id];
        unset($a['status'], $b['status'], $b['beslistDoor']);
        if (($t['status'] ?? '') !== 'aangevraagd' || !in_array($n[$id]['status'] ?? '', ['goed', 'afgewezen'], true)
            || !gelijk($a, $b) || ($n[$id]['beslistDoor'] ?? '') !== $naam) return $nee;
    }
    $kidIds = array_column(is_array($oud['kids'] ?? null) ? $oud['kids'] : [], 'id');
    foreach ($n as $id => $t) {
        if (isset($o[$id])) continue;
        if (($t['bron'] ?? '') !== 'ouder' || ($t['status'] ?? '') !== 'goed' || ($t['door'] ?? '') !== $naam) return $nee;
        if (!in_array($t['kid'] ?? null, $kidIds, true)) return 'Dit kind bestaat niet (meer).';
        $bedrag = $t['amount'] ?? null;
        $ref = (string)($t['ref'] ?? '');
        // Klusjes en taken met de waarden van dit kind.
        $klusjes = array_column(klusjes_voor($oud, (string)($t['kid'] ?? '')), null, 'id');
        $taken = array_column(taken_voor($oud, (string)($t['kid'] ?? '')), null, 'id');
        if (($t['type'] ?? '') === 'klus') {
            if (!isset($klusjes[$ref]) || $bedrag !== $klusjes[$ref]['waarde']) return 'Onbekend klusje.';
        } elseif (($t['type'] ?? '') === 'ster') {
            if (!isset($taken[$ref]) || $bedrag !== 0) return 'Onbekende taak.';
        } elseif (($t['type'] ?? '') === 'taakklaar') {
            if (!isset($taken[$ref]) || $bedrag !== $taken[$ref]['beloning']) return 'Onbekende taak.';
        } elseif (($t['type'] ?? '') === 'overig') {
            if (!is_int($bedrag) || $bedrag < 1 || $bedrag > 20) return 'Familie kan alleen muntjes geven, niet afhalen.';
        } else {
            return $nee;
        }
        if (!is_string($t['label'] ?? null) || mb_strlen($t['label']) > 60 || mb_strlen((string)($t['msg'] ?? '')) > 200) return $nee;
    }
    return null;
}

// Vorm van kinderen en kaarten bij het opslaan door een ouder. De app laat alleen nette waarden toe;
// dit is de controle op de server, zodat er nooit HTML of een vreemd adres in de gegevens komt.
function kaarten_fout(array $data): ?string {
    $id = fn($v): bool => is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v) === 1;
    $naam = fn($v): bool => is_string($v) && $v !== '' && mb_strlen($v) <= 60 && !preg_match('/[<>&"]/', $v);
    $kleur = fn($v): bool => is_string($v) && preg_match('/^#[0-9A-Fa-f]{3,8}$/', $v) === 1;
    foreach (is_array($data['kids'] ?? null) ? $data['kids'] : [] as $k) {
        if (!is_array($k) || !$id($k['id'] ?? null)) return 'Een kind heeft een ongeldige code.';
        if (!$naam($k['naam'] ?? null)) return 'De naam van een kind mag geen < > & of " bevatten.';
        if (!$kleur($k['kleur'] ?? null) || !$kleur($k['zacht'] ?? null)) return 'Een kind heeft een ongeldige kleur.';
        if (isset($k['verjaardag'])) {   // afteller op de tablet: 'JJJJ-MM-DD', niet in de toekomst
            $v = $k['verjaardag'];
            if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
                || (int)$m[1] < 1900 || $v > date('Y-m-d', time() + 86400)) return 'Een kind heeft een ongeldige verjaardag.';
        }
    }
    foreach (['klusjes' => 'klusje', 'taken' => 'taak', 'beloningen' => 'beloning'] as $lijst => $wat) {
        foreach (is_array($data[$lijst] ?? null) ? $data[$lijst] : [] as $x) {
            if (!is_array($x) || !$id($x['id'] ?? null)) return 'Een ' . $wat . ' heeft een ongeldige code.';
            if (!$naam($x['naam'] ?? null)) return 'De naam van een ' . $wat . ' mag geen < > & of " bevatten.';
            if (isset($x['icon']) && (!is_string($x['icon']) || !preg_match('/^[a-z0-9-]{0,30}$/', $x['icon']))) return 'Een ' . $wat . ' heeft een ongeldig plaatje.';
        }
    }
    foreach (is_array($data['beloningen'] ?? null) ? $data['beloningen'] : [] as $b) {
        $spel = $b['spel'] ?? '';
        if ($spel !== '' && (!is_string($spel) || !preg_match('#^https://[a-z0-9.-]+(/[^\s"<>]*)?$#i', $spel))) return 'Een spelletje heeft een ongeldig adres.';
    }
    return null;
}

/* ---- widget ---- */

// Begin van de huidige week in ms, net als weekStart() in de app (weekBegin: 0 = zondag … 6 = zaterdag).
function week_start(array $data): int {
    $begin = is_int($data['weekBegin'] ?? null) && $data['weekBegin'] >= 0 && $data['weekBegin'] <= 6 ? $data['weekBegin'] : 1;
    $terug = ((int)date('w') - $begin + 7) % 7;
    return strtotime("today -$terug days") * 1000;
}

// Taken of klusjes zoals ze voor één kind gelden: uitgezette weg, eigen sterren, beloning
// of opbrengst toegepast (net als voorKind in de app).
function voor_kind(array $lijst, string $kid): array {
    $uit = [];
    foreach ($lijst as $t) {
        if (!is_array($t) || !isset($t['id'])) continue;
        $p = is_array($t['perKind'] ?? null) && is_array($t['perKind'][$kid] ?? null) ? $t['perKind'][$kid] : [];
        if (!empty($p['uit'])) continue;
        foreach (['doel', 'beloning', 'waarde'] as $v) if (!empty($p[$v])) $t[$v] = (int)$p[$v];
        $uit[] = $t;
    }
    return $uit;
}
function taken_voor(array $data, string $kid): array { return voor_kind($data['taken'] ?? [], $kid); }
function klusjes_voor(array $data, string $kid): array { return voor_kind($data['klusjes'] ?? [], $kid); }

// Wat de widget van één kind laat zien. Rekent hetzelfde als de app (saldo min gereserveerd).
function samenvatting(array $data, string $kid): ?array {
    $kind = null;
    foreach ($data['kids'] ?? [] as $k) if (($k['id'] ?? '') === $kid) $kind = $k;
    if (!$kind) return null;
    $weekStart = week_start($data);
    $saldo = 0; $gereserveerd = 0; $open = 0; $week = 0; $laatste = null;
    $sterren = 0; $perTaak = []; $voltooid = [];
    foreach ($data['tx'] ?? [] as $t) {
        if (($t['kid'] ?? '') !== $kid) continue;
        $bedrag = (int)($t['amount'] ?? 0);
        $status = $t['status'] ?? '';
        $dezeWeek = ($t['ts'] ?? 0) >= $weekStart;
        if (($t['type'] ?? '') === 'ster' && $status === 'goed' && $dezeWeek) {
            $sterren++;
            $perTaak[$t['ref']] = ($perTaak[$t['ref']] ?? 0) + 1;
        }
        if (($t['type'] ?? '') === 'taakklaar' && $dezeWeek) $voltooid[$t['ref']] = true;
        if ($status === 'goed') {
            $saldo += $bedrag;
            if (($t['type'] ?? '') === 'klus' && ($t['ts'] ?? 0) >= $weekStart) $week += $bedrag;
        } elseif ($status === 'aangevraagd') {
            $open++;
            if ($bedrag < 0) $gereserveerd -= $bedrag;
        }
        if ($status !== 'afgewezen' && ($t['type'] ?? '') !== 'begin' && (!$laatste || ($t['ts'] ?? 0) > $laatste['ts'])) {
            $laatste = ['label' => (string)($t['label'] ?? ''), 'bedrag' => $bedrag, 'status' => $status, 'ts' => (int)($t['ts'] ?? 0)];
        }
    }
    // Voor de widget: eerst de taken op slot, dan waar al sterren op staan, dan de rest (de widget toont de eerste 3).
    $taken = array_column(taken_voor($data, $kid), null, 'id');
    $focus = array_values(array_unique(array_merge(is_array($kind['vast'] ?? null) ? $kind['vast'] : [], array_keys($perTaak), array_keys($taken))));
    $gekozen = [];
    foreach ($focus as $id) {
        if (!isset($taken[$id])) continue;
        $n = $perTaak[$id] ?? 0;
        $doel = (int)$taken[$id]['doel'];
        $gekozen[] = ['naam' => $taken[$id]['naam'], 'sterren' => min($n, $doel), 'doel' => $doel, 'klaar' => isset($voltooid[$id]) || $n >= $doel];
    }
    return [
        'naam' => $kind['naam'], 'thema' => $kind['thema'] ?? 'geen', 'kleur' => $kind['kleur'], 'zacht' => $kind['zacht'],
        'saldo' => $saldo - $gereserveerd, 'gereserveerd' => $gereserveerd, 'open' => $open,
        'week' => $week, 'maxWeek' => (int)($data['maxWeek'] ?? 7), 'laatste' => $laatste,
        'heeftTaken' => count($taken) > 0, 'sterren' => $sterren, 'taken' => $gekozen,
    ];
}

function widget_wie(): ?array {
    global $db;
    $token = $_SERVER['HTTP_X_WIDGET'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $db->prepare('SELECT id, kid, laatst FROM widgets WHERE token_hash = ?');
    $st->execute([hash('sha256', $token)]);
    $w = $st->fetch();
    $st->closeCursor();   // anders wacht de UPDATE hieronder niet op een ander verzoek (zie busy_timeout)
    if ($w && (int)$w['laatst'] < time() - 60) {
        // Alleen bijhouden wanneer de widget er was: lukt het niet, dan de volgende keer (10 dec: 500 hier).
        try {
            $db->prepare('UPDATE widgets SET laatst = ? WHERE id = ?')->execute([time(), $w['id']]);
        } catch (PDOException $e) { /* volgende keer */ }
    }
    return $w ?: null;
}

// Widgets waarvan het kind er na deze wijziging anders uitziet.
function widgets_met_wijziging(array $oud, array $nieuw): array {
    global $db;
    $uit = [];
    foreach ($db->query('SELECT id, kid, fcm FROM widgets WHERE fcm IS NOT NULL')->fetchAll() as $w) {
        if (!gelijk(samenvatting($oud, $w['kid']), samenvatting($nieuw, $w['kid']))) $uit[] = $w;
    }
    return $uit;
}

function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

function http_post(string $url, string $body, array $headers): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $antwoord = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return [$code, $antwoord];
}

function firebase(): ?array {
    $pad = getenv('FIREBASE_SLEUTEL');
    if (!$pad || !is_readable($pad)) return null;
    $sa = json_decode((string)file_get_contents($pad), true);
    return is_array($sa) && isset($sa['private_key'], $sa['client_email'], $sa['project_id']) ? $sa : null;
}

// Toegangssleutel voor Firebase (OAuth, 1 uur geldig, bewaard in de database).
function google_token(array $sa): ?string {
    $cache = json_decode((string)instelling('fcm_toegang'), true);
    if (is_array($cache) && ($cache['tot'] ?? 0) > time() + 60) return $cache['token'];
    $nu = time();
    $deel = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . b64url(json_encode([
        'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $nu, 'exp' => $nu + 3600,
    ]));
    if (!openssl_sign($deel, $handtekening, $sa['private_key'], OPENSSL_ALGO_SHA256)) return null;
    [$code, $antwoord] = http_post('https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $deel . '.' . b64url($handtekening),
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    $j = json_decode($antwoord, true);
    if ($code !== 200 || empty($j['access_token'])) { error_log('Muntjes: geen Firebase-token: ' . $antwoord); return null; }
    zet_instelling('fcm_toegang', json_encode(['token' => $j['access_token'], 'tot' => $nu + (int)($j['expires_in'] ?? 3600)]));
    return $j['access_token'];
}

// Stuurt een stil seintje naar de widgets; die halen daarna zelf het nieuwe saldo op.
function stuur_push(array $widgets, bool $alleenTesten = false): array {
    global $db;
    $sa = firebase();
    if (!$sa) return ['fout' => 'Geen Firebase-sleutel op de server.'];
    $token = google_token($sa);
    if (!$token) return ['fout' => 'Firebase gaf geen toegang.'];
    $uitslag = [];
    foreach ($widgets as $w) {
        [$code, $antwoord] = http_post('https://fcm.googleapis.com/v1/projects/' . $sa['project_id'] . '/messages:send',
            json_encode(['validate_only' => $alleenTesten, 'message' => [
                'token' => $w['fcm'], 'data' => ['t' => 'ververs'], 'android' => ['priority' => 'high'],
            ]]), ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
        // Token bestaat niet meer (app verwijderd): niet meer naar sturen.
        if (!$alleenTesten && ($code === 404 || ($code === 400 && str_contains($antwoord, 'registration token')))) {
            $db->prepare('UPDATE widgets SET fcm = NULL WHERE id = ?')->execute([$w['id']]);
        }
        $uitslag[] = ['code' => $code, 'antwoord' => json_decode($antwoord, true)];
    }
    return $uitslag;
}

// Sleutel per timer (HMAC met een geheim dat alleen op de server staat).
function speel_sleutel(string $timerId): string {
    $geheim = instelling('speel_geheim');
    if ($geheim === null) { $geheim = bin2hex(random_bytes(32)); zet_instelling('speel_geheim', $geheim); }
    return substr(hash_hmac('sha256', 'speeltijd:' . $timerId, $geheim), 0, 32);
}

// Na het opslaan door een ouder: verdwenen geschiedenis in het archief zetten (niet de eigen
// aanvragen die een kind intrekt; die komen via de tablet), en tablets en widgets van een
// verwijderd kind ontkoppelen.
function opruimen(array $oud, array $nieuw): void {
    global $db;
    $nieuwIds = [];
    foreach ($nieuw['tx'] ?? [] as $t) if (is_array($t) && isset($t['id'])) $nieuwIds[(string)$t['id']] = true;
    $bewaar = $db->prepare('INSERT INTO archief (tx, weg) VALUES (?, ?)');
    foreach ($oud['tx'] ?? [] as $t) {
        if (!is_array($t) || !isset($t['id']) || isset($nieuwIds[(string)$t['id']])) continue;
        if (($t['status'] ?? '') === 'aangevraagd') continue;
        $bewaar->execute([json_encode($t, JSON_UNESCAPED_UNICODE), time()]);
    }
    $kids = array_column(is_array($nieuw['kids'] ?? null) ? $nieuw['kids'] : [], 'id');
    foreach (is_array($oud['kids'] ?? null) ? $oud['kids'] : [] as $k) {
        $id = (string)($k['id'] ?? '');
        if ($id === '' || in_array($id, $kids, true)) continue;
        $db->prepare('DELETE FROM apparaten WHERE kid = ?')->execute([$id]);
        $db->prepare('DELETE FROM widgets WHERE kid = ?')->execute([$id]);
    }
}

function gebruikers_lijst(): array {
    global $db;
    return array_map(fn($g) => ['id' => (int)$g['id'], 'naam' => $g['naam'], 'rol' => $g['rol']],
        $db->query('SELECT id, naam, rol FROM gebruikers ORDER BY rol DESC, aangemaakt')->fetchAll());
}
function aantal_ouders(int $behalve = 0): int {
    global $db;
    $st = $db->prepare("SELECT COUNT(*) FROM gebruikers WHERE rol = 'ouder' AND id != ?");
    $st->execute([$behalve]);
    return (int)$st->fetchColumn();
}

/* ---- acties ---- */
if ($cli) return;   // timers.php gebruikt alleen de functies
switch ($actie) {
    case 'status': {
        $w = wie();
        // Wie al ingelogd is (van voor deze functie), wordt hier alsnog een bekend apparaat.
        if ($w && $w['rol'] !== 'kind' && !bekend_apparaat()) bekend_zetten($w['id']);
        out(['rol' => $w['rol'] ?? null, 'kid' => $w['kid'] ?? null, 'naam' => $w['naam'] ?? null, 'id' => $w['id'] ?? null]);
    }

    case 'inloggen': {
        need_post();
        $g = gebruiker_met_pin((string)($in['pin'] ?? ''));
        sessie_nodig();
        session_regenerate_id(true);
        $_SESSION['gebruiker'] = (int)$g['id'];
        bekend_zetten((int)$g['id']);
        out(['ok' => true]);
    }

    case 'uitloggen': {
        need_post();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        // Ook de cookie weghalen, anders maakt het volgende verzoek meteen weer een lege sessie.
        $c = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => 1, 'path' => $c['path'], 'secure' => $c['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        out(['ok' => true]);
    }

    // Tablet koppelen, stap 1: pincode van een ouder, dan de lijst met kinderen.
    case 'koppelstart': {
        need_post();
        $g = gebruiker_met_pin((string)($in['pin'] ?? ''));
        if ($g['rol'] !== 'ouder') fail('Alleen papa of mama kan een tablet koppelen.', 403);
        sessie_nodig();
        $_SESSION['koppel_tot'] = time() + 300;
        $s = lees_staat();
        $kids = $s ? (json_decode($s['data'], true)['kids'] ?? []) : [];
        out(['kids' => array_map(fn($k) => [
            'id' => $k['id'], 'naam' => $k['naam'], 'kleur' => $k['kleur'], 'zacht' => $k['zacht'],
        ], $kids)]);
    }

    // Stap 2: kind kiezen. De tablet krijgt een sleutel; op de server staat alleen de hash.
    case 'koppel': {
        need_post();
        if (($_SESSION['koppel_tot'] ?? 0) < time()) fail('Vul eerst opnieuw de pincode in.', 403);
        $kid = (string)($in['kid'] ?? '');
        $s = lees_staat();
        $kids = $s ? array_column(json_decode($s['data'], true)['kids'] ?? [], 'id') : [];
        if (!in_array($kid, $kids, true)) fail('Dit kind bestaat niet (meer).', 404);
        unset($_SESSION['koppel_tot']);
        $token = bin2hex(random_bytes(32));
        $db->prepare('INSERT INTO apparaten (token_hash, kid, aangemaakt, laatst) VALUES (?, ?, ?, ?)')
           ->execute([hash('sha256', $token), $kid, time(), time()]);
        out(['token' => $token, 'kid' => $kid]);
    }

    case 'staat': {
        if (!wie()) fail('Niet ingelogd.', 401);
        $s = lees_staat();
        if ($s && (int)$s['versie'] === (int)($_GET['sinds'] ?? -1)) {
            http_response_code(204);
            exit;
        }
        stuur_staat($s);
    }

    case 'opslaan': {
        need_post();
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if (!isset($in['data']) || !is_array($in['data']) || !is_array($in['data']['kids'] ?? null)) fail('Ongeldige gegevens.');
        // Opnieuw inlezen als objecten, zodat {} ook als {} wordt bewaard.
        $obj = json_decode($raw)->data;

        $db->exec('BEGIN IMMEDIATE');
        $transactie = true;
        $s = lees_staat();
        $huidig = $s ? (int)$s['versie'] : 0;
        if ((int)($in['versie'] ?? -1) !== $huidig) {
            $db->exec('ROLLBACK');
            $transactie = false;
            stuur_staat($s, 409);
        }
        // Instellingen die nog niet op de server staan (van na een update) vult de app zelf aan
        // met de standaardwaarde. Die neemt een tablet of familielid niet mee; dat doet een ouder.
        if ($s && $w['rol'] !== 'ouder') {
            $opgeslagen = json_decode($s['data'], true);
            foreach (array_keys($in['data']) as $k) {
                if (array_key_exists($k, $opgeslagen) || in_array($k, ['tx', 'nextId', 'focus', 'timers'], true)) continue;
                unset($in['data'][$k], $obj->$k);
            }
        }
        $data = json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($w['rol'] === 'kind') {
            if (!$s) fail('Dit mag alleen papa of mama aanpassen.', 403);
            $fout = kind_fout(json_decode($s['data'], true), $in['data'], $w['kid']);
            if ($fout) fail($fout, 403);
        } elseif ($w['rol'] === 'familie') {
            if (!$s) fail('Dit mag alleen papa of mama aanpassen.', 403);
            $fout = familie_fout(json_decode($s['data'], true), $in['data'], $w['naam']);
            if ($fout) fail($fout, 403);
        } else {
            // 403: de app gooit de wijziging dan weg en haalt de gegevens opnieuw op.
            $fout = kaarten_fout($in['data']);
            if ($fout) fail($fout, 403);
        }
        $db->prepare('INSERT INTO staat (id, versie, data, bijgewerkt) VALUES (1, ?, ?, ?)
                      ON CONFLICT(id) DO UPDATE SET versie = excluded.versie, data = excluded.data, bijgewerkt = excluded.bijgewerkt')
           ->execute([$huidig + 1, $data, time()]);
        if ($s && $w['rol'] === 'ouder') opruimen(json_decode($s['data'], true), $in['data']);
        $db->exec('COMMIT');
        $transactie = false;
        // Pas na het antwoord de widgets een seintje geven, zodat opslaan niet trager wordt.
        // Ook de ouders een melding sturen bij een nieuwe aanvraag van een tablet.
        $oudeData = $s ? json_decode($s['data'], true) : [];
        $teSturen = widgets_met_wijziging($oudeData, $in['data']);
        $aanvraagKid = $w['rol'] === 'kind' ? $w['kid'] : null;
        $beslisser = $w['rol'] === 'ouder' ? $w['id'] : null;
        register_shutdown_function(function () use ($teSturen, $aanvraagKid, $oudeData, $in, $beslisser) {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            if ($teSturen) stuur_push($teSturen);
            if ($aanvraagKid) {
                try { aanvragen_melden($oudeData, $in['data'], $aanvraagKid); }
                catch (Throwable $e) { error_log('muntjes aanvraag-push: ' . $e->getMessage()); }
            }
            try { aanvragen_opruimen($oudeData, $in['data'], $beslisser); }
            catch (Throwable $e) { error_log('muntjes opruim-push: ' . $e->getMessage()); }
        });
        out(['versie' => $huidig + 1]);
    }

    case 'apparaten': {
        need_ouder();
        $rijen = $db->query("SELECT id, kid, aangemaakt, laatst, 'tablet' AS soort FROM apparaten
                             UNION ALL SELECT id, kid, aangemaakt, laatst, 'widget' AS soort FROM widgets ORDER BY aangemaakt")->fetchAll();
        out(['apparaten' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'kid' => $r['kid'], 'aangemaakt' => (int)$r['aangemaakt'], 'laatst' => (int)$r['laatst'], 'soort' => $r['soort'],
        ], $rijen)]);
    }

    case 'ontkoppel': {
        need_post();
        need_ouder();
        $tabel = ($in['soort'] ?? '') === 'widget' ? 'widgets' : 'apparaten';
        $db->prepare("DELETE FROM $tabel WHERE id = ?")->execute([(int)($in['id'] ?? 0)]);
        out(['ok' => true]);
    }

    // Eigen pincode wijzigen (ouder en familie)
    case 'pin': {
        need_post();
        $w = need_volwassene();
        wijzig_limiet($w['id']);
        slot_controleren(false);   // ook tijdens het totaalslot: dan wil je juist je pincode kunnen wijzigen
        $st = $db->prepare('SELECT pin_hash FROM gebruikers WHERE id = ?');
        $st->execute([$w['id']]);
        $oudHash = (string)$st->fetchColumn();
        $st->closeCursor();
        if (!password_verify((string)($in['oud'] ?? ''), $oudHash)) slot_fout();
        slot_ok();
        $nieuw = (string)($in['nieuw'] ?? '');
        if (!preg_match('/^\d{4,8}$/', $nieuw)) fail('De nieuwe pincode moet uit 4 tot 8 cijfers bestaan.');
        if (pin_in_gebruik($nieuw, $w['id'])) fail('Deze pincode is al van iemand anders. Kies een andere.');
        $db->prepare('UPDATE gebruikers SET pin_hash = ? WHERE id = ?')->execute([password_hash($nieuw, PASSWORD_DEFAULT), $w['id']]);
        bekend_zetten($w['id']);   // oude cookies (andere telefoons) zijn nu ongeldig, deze krijgt een nieuwe
        out(['ok' => true]);
    }

    case 'gebruikers': {
        need_ouder();
        out(['gebruikers' => gebruikers_lijst()]);
    }

    // Gebruiker toevoegen of aanpassen (alleen ouders). Pincode verplicht bij nieuw, anders optioneel.
    case 'gebruiker': {
        need_post();
        $w = need_ouder();
        $id = (int)($in['id'] ?? 0);
        $naam = trim(str_replace(['<', '>', '&', '"'], '', (string)($in['naam'] ?? '')));
        $rol = (string)($in['rol'] ?? '');
        $pin = (string)($in['pin'] ?? '');
        if ($naam === '' || mb_strlen($naam) > 30) fail('Vul een naam in (maximaal 30 tekens).');
        if (!in_array($rol, ['ouder', 'familie'], true)) fail('Kies Ouder of Familie.');
        if (($id === 0 || $pin !== '') && !preg_match('/^\d{4,8}$/', $pin)) fail('De pincode moet uit 4 tot 8 cijfers bestaan.');
        if ($pin !== '' && pin_in_gebruik($pin, $id)) fail('Deze pincode is al van iemand anders. Kies een andere.');
        if ($id === 0) {
            $db->prepare('INSERT INTO gebruikers (naam, rol, pin_hash, aangemaakt) VALUES (?, ?, ?, ?)')
               ->execute([$naam, $rol, password_hash($pin, PASSWORD_DEFAULT), time()]);
        } else {
            if ($rol !== 'ouder' && aantal_ouders($id) === 0) fail('Er moet altijd minstens één ouder zijn.');
            $db->prepare('UPDATE gebruikers SET naam = ?, rol = ? WHERE id = ?')->execute([$naam, $rol, $id]);
            if ($pin !== '') $db->prepare('UPDATE gebruikers SET pin_hash = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
        }
        out(['gebruikers' => gebruikers_lijst()]);
    }

    case 'gebruiker_weg': {
        need_post();
        need_ouder();
        $id = (int)($in['id'] ?? 0);
        if (aantal_ouders($id) === 0) fail('Er moet altijd minstens één ouder zijn.');
        $db->prepare('DELETE FROM gebruikers WHERE id = ?')->execute([$id]);
        $db->prepare('DELETE FROM push WHERE gebruiker = ?')->execute([$id]);
        out(['gebruikers' => gebruikers_lijst()]);
    }

    // Widget koppelen, stap 1: pincode van een ouder → lijst met kinderen + een koppelkaartje (5 minuten geldig).
    case 'widget_start': {
        need_post();
        $g = gebruiker_met_pin((string)($in['pin'] ?? ''));
        if ($g['rol'] !== 'ouder') fail('Alleen papa of mama kan een widget koppelen.', 403);
        $db->prepare('DELETE FROM kaartjes WHERE tot < ?')->execute([time()]);
        $kaartje = bin2hex(random_bytes(16));
        $db->prepare('INSERT INTO kaartjes (hash, tot) VALUES (?, ?)')->execute([hash('sha256', $kaartje), time() + 300]);
        $s = lees_staat();
        $kids = $s ? (json_decode($s['data'], true)['kids'] ?? []) : [];
        out(['kaartje' => $kaartje, 'kids' => array_map(fn($k) => ['id' => $k['id'], 'naam' => $k['naam']], $kids)]);
    }

    // Stap 2: kind kiezen. De widget krijgt een sleutel die alleen mag lezen.
    case 'widget_koppel': {
        need_post();
        $st = $db->prepare('DELETE FROM kaartjes WHERE hash = ? AND tot >= ?');
        $st->execute([hash('sha256', (string)($in['kaartje'] ?? '')), time()]);
        if ($st->rowCount() !== 1) fail('Vul eerst opnieuw de pincode in.', 403);
        $kid = (string)($in['kid'] ?? '');
        $s = lees_staat();
        if (!$s || !samenvatting(json_decode($s['data'], true), $kid)) fail('Dit kind bestaat niet (meer).', 404);
        $fcm = is_string($in['fcm'] ?? null) && strlen($in['fcm']) < 500 ? $in['fcm'] : null;
        $sleutel = bin2hex(random_bytes(32));
        $db->prepare('INSERT INTO widgets (token_hash, kid, fcm, aangemaakt, laatst) VALUES (?, ?, ?, ?, ?)')
           ->execute([hash('sha256', $sleutel), $kid, $fcm, time(), time()]);
        out(['sleutel' => $sleutel, 'kid' => $kid]);
    }

    case 'widget': {
        $w = widget_wie();
        if (!$w) fail('Deze widget is niet (meer) gekoppeld.', 401);
        $s = lees_staat();
        $sv = $s ? samenvatting(json_decode($s['data'], true), $w['kid']) : null;
        if (!$sv) fail('Dit kind bestaat niet meer.', 410);
        out($sv);
    }

    // Firebase geeft de widget soms een nieuw adres voor pushberichten.
    case 'widget_fcm': {
        need_post();
        $w = widget_wie();
        if (!$w) fail('Deze widget is niet (meer) gekoppeld.', 401);
        $fcm = is_string($in['fcm'] ?? null) && strlen($in['fcm']) < 500 ? $in['fcm'] : null;
        $db->prepare('UPDATE widgets SET fcm = ? WHERE id = ?')->execute([$fcm, $w['id']]);
        out(['ok' => true]);
    }

    case 'widget_ontkoppel': {
        need_post();
        $w = widget_wie();
        if ($w) $db->prepare('DELETE FROM widgets WHERE id = ?')->execute([$w['id']]);
        out(['ok' => true]);
    }

    // Spelletje-beloning: sleutel voor het spel om de resttijd van één timer op te vragen.
    case 'speelsleutel': {
        $w = wie();
        if (!$w) fail('Log eerst in.', 401);
        $id = (string)($_GET['timer'] ?? '');
        $s = lees_staat();
        $data = $s ? json_decode($s['data'], true) : [];
        $timer = null;
        foreach ($data['timers'] ?? [] as $t) if ((string)($t['id'] ?? '') === $id) $timer = $t;
        $bel = null;
        foreach ($data['beloningen'] ?? [] as $b) if ($timer && ($b['id'] ?? '') === ($timer['ref'] ?? '')) $bel = $b;
        if (!$timer || !$bel || empty($bel['spel'])) fail('Deze speeltijd bestaat niet (meer).', 404);
        if ($w['rol'] === 'kind' && ($timer['kid'] ?? '') !== $w['kid']) fail('Dit mag alleen papa of mama.', 403);
        out(['sleutel' => speel_sleutel($id)]);
    }

    // Voor het spel (ander domein): hoeveel speeltijd is er nog? Alleen met de sleutel van die timer,
    // en alleen de status en de resttijd (geen gezinsgegevens).
    case 'speeltijd': {
        header('Access-Control-Allow-Origin: *');
        $id = (string)($_GET['timer'] ?? '');
        if ($id === '' || !hash_equals(speel_sleutel($id), (string)($_GET['sleutel'] ?? ''))) fail('Onbekende speeltijd.', 403);
        $s = lees_staat();
        $data = $s ? json_decode($s['data'], true) : [];
        foreach ($data['timers'] ?? [] as $t) {
            if ((string)($t['id'] ?? '') !== $id) continue;
            $status = (string)($t['status'] ?? '');
            $rest = $status === 'loopt' ? max(0, ((float)($t['eind'] ?? 0) - microtime(true) * 1000) / 1000) : (float)($t['rest'] ?? 0);
            out(['status' => $status, 'rest' => (int)ceil($rest), 'naam' => (string)($t['naam'] ?? '')]);
        }
        out(['status' => 'weg', 'rest' => 0]);   // gestopt of afgerond
    }

    // Berichtjes: een kind schrijft papa en mama, en zij schrijven terug. Familie doet niet mee.
    case 'berichten': {
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if ($w['rol'] === 'familie') fail('Berichtjes zijn alleen voor papa en mama.', 403);
        if ($w['rol'] === 'kind' && !berichten_aan($w['kid'])) fail('Berichtjes staan uit.', 403);
        $v = (int)(instelling('berichten_versie') ?? 0);
        if ($v === (int)($_GET['v'] ?? -1)) { http_response_code(204); exit; }
        if ($w['rol'] === 'kind') {
            $st = $db->prepare('SELECT * FROM (SELECT id, kid, van, naam, tekst, ts, gelezen FROM berichten WHERE kid = ? ORDER BY id DESC LIMIT 200) ORDER BY id');
            $st->execute([$w['kid']]);
        } else {
            $st = $db->query('SELECT * FROM (SELECT id, kid, van, naam, tekst, ts, gelezen FROM berichten ORDER BY id DESC LIMIT 400) ORDER BY id');
        }
        out(['v' => $v, 'berichten' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'kid' => $r['kid'], 'van' => $r['van'], 'naam' => $r['naam'],
            'tekst' => $r['tekst'], 'ts' => (int)$r['ts'] * 1000, 'gelezen' => (bool)$r['gelezen'],
        ], $st->fetchAll())]);
    }

    case 'bericht': {
        need_post();
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if ($w['rol'] === 'familie') fail('Berichtjes zijn alleen voor papa en mama.', 403);
        $tekst = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', (string)($in['tekst'] ?? '')) ?? '');
        if ($tekst === '') fail('Typ eerst een berichtje.');
        if (mb_strlen($tekst) > 500) fail('Dat berichtje is te lang.');
        $s = lees_staat();
        $kids = $s ? array_column(json_decode($s['data'], true)['kids'] ?? [], null, 'id') : [];
        if ($w['rol'] === 'kind') {
            $kid = $w['kid'];
            if (empty($kids[$kid]['berichten'])) fail('Berichtjes staan uit.', 403);
            $van = 'kind';
            $naam = (string)($kids[$kid]['naam'] ?? $kid);
            $st = $db->prepare("SELECT COUNT(*) FROM berichten WHERE kid = ? AND van = 'kind' AND ts > ?");
            $st->execute([$kid, time() - 600]);
            $recent = (int)$st->fetchColumn();
            $st->closeCursor();
            if ($recent >= 30) fail('Je hebt al heel veel berichtjes gestuurd. Wacht even.', 429);
        } else {
            $kid = (string)($in['kid'] ?? '');
            if (!isset($kids[$kid])) fail('Onbekend kind.');
            if (empty($kids[$kid]['berichten'])) fail('Berichtjes staan uit voor ' . ($kids[$kid]['naam'] ?? 'dit kind') . '. Zet ze aan in Beheer.', 403);
            $van = 'ouder';
            $naam = $w['naam'];
        }
        $db->exec('BEGIN IMMEDIATE');
        $transactie = true;
        $db->prepare('INSERT INTO berichten (kid, van, naam, tekst, ts) VALUES (?, ?, ?, ?, ?)')->execute([$kid, $van, $naam, $tekst, time()]);
        $id = (int)$db->lastInsertId();
        $db->prepare('DELETE FROM berichten WHERE ts < ?')->execute([time() - 90 * 86400]);
        zet_instelling('berichten_versie', (string)((int)(instelling('berichten_versie') ?? 0) + 1));
        $db->exec('COMMIT');
        $transactie = false;
        // Na het antwoord: pushmelding naar de ouders (niet naar wie het zelf stuurde).
        $kindNaam = (string)($kids[$kid]['naam'] ?? $kid);
        $behalve = $van === 'ouder' ? $w['id'] : null;
        register_shutdown_function(function () use ($kid, $kindNaam, $van, $naam, $tekst, $behalve) {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { bericht_melden($kid, $kindNaam, $van, $naam, $tekst, $behalve); }
            catch (Throwable $e) { error_log('muntjes bericht-push: ' . $e->getMessage()); }
        });
        out(['id' => $id]);
    }

    case 'bericht_gelezen': {
        need_post();
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if ($w['rol'] === 'familie') fail('Berichtjes zijn alleen voor papa en mama.', 403);
        if ($w['rol'] === 'kind' && !berichten_aan($w['kid'])) fail('Berichtjes staan uit.', 403);
        [$kid, $van] = $w['rol'] === 'kind' ? [$w['kid'], 'ouder'] : [(string)($in['kid'] ?? ''), 'kind'];
        $st = $db->prepare('UPDATE berichten SET gelezen = 1 WHERE kid = ? AND van = ? AND gelezen = 0');
        $st->execute([$kid, $van]);
        if ($st->rowCount()) zet_instelling('berichten_versie', (string)((int)(instelling('berichten_versie') ?? 0) + 1));
        out(['ok' => true]);
    }

    // Kladblok: alleen het kind zelf (tablet) leest en schrijft zijn eigen blaadjes.
    case 'kladblok': {
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if ($w['rol'] !== 'kind') fail('Het kladblok is alleen voor de tablet.', 403);
        if (!kladblok_aan($w['kid'])) fail('Het kladblok staat uit.', 403);
        $st = $db->prepare('SELECT data, ts FROM kladblok WHERE kid = ?');
        $st->execute([$w['kid']]);
        $r = $st->fetch();
        $d = $r ? json_decode($r['data'], true) : null;
        out(['blaadjes' => is_array($d['blaadjes'] ?? null) ? $d['blaadjes'] : [], 'nu' => (int)($d['nu'] ?? 0), 'ts' => $r ? (int)$r['ts'] * 1000 : 0]);
    }

    case 'kladblok_bewaar': {
        need_post();
        $w = wie();
        if (!$w) fail('Niet ingelogd.', 401);
        if ($w['rol'] !== 'kind') fail('Het kladblok is alleen voor de tablet.', 403);
        if (!kladblok_aan($w['kid'])) fail('Het kladblok staat uit.', 403);
        $bl = $in['blaadjes'] ?? null;
        if (!is_array($bl) || !array_is_list($bl) || count($bl) < 1 || count($bl) > 10) fail('Ongeldig kladblok.');
        $schoon = [];
        foreach ($bl as $b) {
            if (!is_string($b)) fail('Ongeldig kladblok.');
            $b = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $b) ?? '';
            if (mb_strlen($b) > 20000) fail('Dat blaadje is te vol. Begin een nieuw blaadje.');
            $schoon[] = $b;
        }
        $nu = max(0, min((int)($in['nu'] ?? 0), count($schoon) - 1));
        $db->prepare('INSERT INTO kladblok (kid, data, ts) VALUES (?, ?, ?) ON CONFLICT(kid) DO UPDATE SET data = excluded.data, ts = excluded.ts')
            ->execute([$w['kid'], json_encode(['blaadjes' => $schoon, 'nu' => $nu], JSON_UNESCAPED_UNICODE), time()]);
        out(['ok' => true]);
    }

    // Meldingen op deze telefoon (Web Push)
    case 'push_sleutel': {
        need_volwassene();
        out(['sleutel' => vapid()['publiek']]);
    }

    case 'push_aan': {
        need_post();
        $w = need_volwassene();
        $endpoint = (string)($in['endpoint'] ?? '');
        $p256dh = (string)($in['keys']['p256dh'] ?? '');
        $auth = (string)($in['keys']['auth'] ?? '');
        if (strlen($endpoint) > 1000 || !push_adres_ok($endpoint) || strlen(b64url_dec($p256dh)) !== 65 || strlen(b64url_dec($auth)) !== 16) {
            fail('Deze browser geeft geen bruikbaar meldingsadres.');
        }
        $db->prepare('INSERT INTO push (gebruiker, endpoint, p256dh, auth, aangemaakt) VALUES (?, ?, ?, ?, ?)
                      ON CONFLICT(endpoint) DO UPDATE SET gebruiker = excluded.gebruiker, p256dh = excluded.p256dh, auth = excluded.auth')
           ->execute([$w['id'], $endpoint, $p256dh, $auth, time()]);
        out(['ok' => true]);
    }

    case 'push_uit': {
        need_post();
        $w = need_volwassene();
        $db->prepare('DELETE FROM push WHERE endpoint = ? AND gebruiker = ?')->execute([(string)($in['endpoint'] ?? ''), $w['id']]);
        out(['ok' => true]);
    }

    case 'push_test': {
        need_post();
        $w = need_volwassene();
        $n = push_naar([$w['id']], ['titel' => 'Muntjes', 'tekst' => 'Meldingen staan aan. Zo ziet "Tijd is om" eruit.', 'tag' => 'test']);
        if (!$n) fail('Er kwam geen melding aan. Zet de meldingen uit en weer aan.', 502);
        out(['ok' => true, 'aantal' => $n]);
    }

    default:
        fail('Onbekende actie.', 404);
}
