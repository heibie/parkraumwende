<?php
/**
 * Quellen-Status-Check
 *
 * Cronjob-URL: https://data.parkraumwende.de/cron/check_sources.php?token=DEIN_CRON_TOKEN
 * Intervall: wöchentlich (KAS-Cronjob)
 *
 * PHP-Port von scripts/check_sources.py - läuft serverseitig statt lokal, weil auf dem
 * All-Inkl-Hosting kein Python zur Verfügung steht. Die Logik ist bewusst zweigeteilt:
 *
 *   1. data/source-status.json wird bei JEDEM Lauf neu berechnet und automatisch direkt
 *      nach main committet (rein informative Ampel auf quellen.html, ändert keine
 *      Chart-Daten, daher unkritisch für Auto-Commit).
 *   2. Weichen die Daten einer "ckan"-Quelle im Portal inhaltlich von unserer lokalen Kopie
 *      ab (Prüfsumme über die CSV, siehe check_ckan), wird ein GitHub Issue angelegt –
 *      einmal pro neuem Portal-Stand, nicht jede Woche. Es wird NICHT versucht, die betroffene CSV automatisch neu
 *      zu berechnen - die Umrechnung Portal-Rohdaten -> unser Jahresformat ist pro Quelle
 *      unterschiedlich (siehe scripts/check_sources.py bzw. README), und falsch generierte
 *      Werte sollen nicht ungeprüft in die Diagramme wandern. Die CSV-Aktualisierung bleibt
 *      ein manueller Schritt (siehe README, "CSV-Daten aktualisieren").
 *
 * "heuristic"-Quellen (keine Live-API) werden ohne Netzwerk-Call geprüft: lokales
 * Änderungsdatum (aus dem letzten Stand übernommen, da hier kein Git-Zugriff besteht)
 * gegen den bekannten Turnus. Das lokale Datum wird nur dann aktuell gehalten, wenn
 * jemand lokal scripts/check_sources.py laufen lässt (das hat Git-Zugriff) und committet -
 * z.B. im Rahmen eines manuellen CSV-Updates.
 */

require __DIR__ . '/_cfg.php';
require __DIR__ . '/github_api.php';

// Token-Check
$token = $_GET['token'] ?? '';
if (!$token || $token !== $cfg['cron']['token']) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$githubToken = $cfg['github']['token'];
$githubRepo  = $cfg['github']['repo'];
$now         = date('c');
$debug       = isset($_GET['debug']);

try {
    $registryRaw = file_get_contents(__DIR__ . '/../data/source-registry.json');
    if ($registryRaw === false) {
        throw new RuntimeException('data/source-registry.json nicht lesbar');
    }
    $registry = json_decode($registryRaw, true);
    if (!$registry) {
        throw new RuntimeException('data/source-registry.json ist kein gültiges JSON');
    }

    $prevStatusRaw = @file_get_contents(__DIR__ . '/../data/source-status.json');
    $prevStatus    = $prevStatusRaw ? (json_decode($prevStatusRaw, true)['sources'] ?? []) : [];

    $results  = [];
    $changed  = [];

    foreach ($registry['categories'] as $cat) {
        foreach ($cat['sources'] as $src) {
            $id     = $src['id'];
            $method = $src['check']['method'];
            $prev   = $prevStatus[$id] ?? [];

            if ($method === 'cron') {
                $result = ['status' => 'ok', 'detail' => $src['check']['note'] ?? ''];
            } elseif ($method === 'ckan') {
                $result = check_ckan($src, $prev);
                if (!empty($result['notify'])) {
                    $changed[] = ['id' => $id, 'title' => $src['title'], 'result' => $result, 'prev' => $prev];
                }
            } elseif ($method === 'heuristic') {
                $result = check_heuristic($src, $prev);
            } else {
                $result = ['status' => 'unknown', 'detail' => "Unbekannte Prüfmethode: {$method}"];
            }

            unset($result['notify']);
            $result['method']        = $method;
            $result['checked_at']    = $now;
            $result['local_updated'] = $result['local_updated'] ?? ($prev['local_updated'] ?? null);
            $results[$id]            = $result;
        }
    }

    $newStatusJson = json_encode(
        ['generated_at' => $now, 'sources' => $results],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) . "\n";

    if ($debug) {
        header('Content-Type: application/json');
        echo $newStatusJson;
        exit;
    }

    $statusUnchanged = $prevStatusRaw !== false && normalize_json($prevStatusRaw) === normalize_json($newStatusJson);

    if (!$statusUnchanged) {
        // Direkt auf Festplatte schreiben - sofort sichtbar ohne Deploy-Umweg (wie latest.json)
        file_put_contents(__DIR__ . '/../data/source-status.json', $newStatusJson);

        github_commit_multiple(
            ['data/source-status.json' => $newStatusJson],
            "data: Quellen-Status aktualisiert ({$now})",
            $githubToken,
            $githubRepo
        );
    }

    $issuesCreated = [];
    foreach ($changed as $c) {
        $issue = github_create_issue(
            "Quelle geändert: {$c['title']}",
            issue_body($c),
            $githubToken,
            $githubRepo
        );
        $issuesCreated[] = $issue['number'] ?? null;
    }

    http_response_code(200);
    echo json_encode([
        'ok'             => true,
        'timestamp'      => $now,
        'checked'        => count($results),
        'status_changed' => !$statusUnchanged,
        'changed'        => count($changed),
        'issues_created' => $issuesCreated,
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}

function normalize_json(string $json): ?string
{
    $data = json_decode($json, true);
    if ($data === null) {
        return null;
    }
    unset($data['generated_at']);
    $sources = $data['sources'] ?? [];
    foreach ($sources as &$s) {
        unset($s['checked_at']);
    }
    unset($s);
    $data['sources'] = $sources;
    return json_encode($data);
}

function issue_body(array $c): string
{
    $r = $c['result'];
    $tail = "Bitte die betroffene CSV bei Bedarf aktualisieren (siehe README, Abschnitt \"CSV-Daten aktualisieren\") "
          . "und dieses Issue danach schließen.\n\n"
          . "_Automatisch erstellt von `cron/check_sources.php`._";
    if (isset($r['portal_hash'])) {
        return "Automatischer Wochen-Check: Die Daten der Quelle **{$c['title']}** im Open-Data-Portal "
             . "weichen inhaltlich von unserer lokalen Kopie ab.\n\n"
             . "- Portal: {$r['portal_rows']} Zeilen\n"
             . "- Lokal: {$r['local_rows']} Zeilen\n\n"
             . "Verglichen wird die CSV-Ressource ohne die FID-Spalte (Prüfsumme über die sortierten Zeilen). "
             . "Ein neues Issue kommt erst, wenn sich der Portal-Stand wieder ändert.\n\n" . $tail;
    }
    $old = $c['prev']['source_modified'] ?? '(unbekannt, erster Check)';
    $new = $r['source_modified'] ?? '(unbekannt)';
    return "Automatischer Wochen-Check hat eine Änderung an der Quelle **{$c['title']}** erkannt.\n\n"
         . "- Zuletzt bekannt: `{$old}`\n"
         . "- Jetzt laut Portal: `{$new}`\n\n"
         . "Bitte in der [Quellen-Übersicht](https://data.parkraumwende.de/quellen.html) gegenprüfen. " . $tail;
}

/**
 * Normalisierte Prüfsumme einer Geoportal-CSV: erste Spalte (FID, wird vom Geoserver bei
 * jedem Export neu vergeben) weg, Zeilen sortiert. So zählen nur echte Inhaltsänderungen.
 */
function csv_content_hash(string $csv): array
{
    $lines = preg_split('/\r?\n/', trim($csv));
    $rows  = [];
    foreach ($lines as $i => $line) {
        if ($i === 0 || $line === '') {
            continue; // Kopfzeile
        }
        $pos    = strpos($line, ',');
        $rows[] = $pos === false ? $line : substr($line, $pos + 1);
    }
    sort($rows, SORT_STRING);
    return ['hash' => sha1(implode("\n", $rows)), 'rows' => count($rows)];
}

/**
 * CKAN-Quelle prüfen. Mit "compare": "csv" in der Registry (nur Quellen, deren lokale CSV
 * eine 1:1-Kopie der Portal-CSV ist: Parkseiten, Parklizenzgebiete-Geodaten) per
 * Inhaltsvergleich, sonst über den Zeitstempel (check_ckan_stamp). Die Zeitstempel im Portal taugen nicht: CKAN harvestet die
 * Geoportal-Datensätze jede Woche neu (neue Zeitstempel ohne Datenänderung), und das Feld
 * "GeoPortal Last Modified Date" gibt es seit Herbst 2026 nicht mehr. Deshalb wird die
 * CSV-Ressource aus dem Portal geladen und inhaltlich mit unserer lokalen Kopie
 * (erste Datei unter "files" in der Registry) verglichen.
 *
 * status "changed" = Portal weicht von unserer Kopie ab. Ein Issue gibt es nur, wenn sich
 * der Portal-Stand seit dem letzten Lauf geändert hat (portal_hash), nicht jede Woche neu.
 */
function check_ckan(array $src, array $prev): array
{
    $dataset = $src['check']['dataset'];
    if (($src['check']['compare'] ?? '') !== 'csv') {
        return check_ckan_stamp($dataset, $prev);
    }
    $url = 'https://opendata.muenchen.de/api/3/action/package_show?id=' . urlencode($dataset);
    $ctx = stream_context_create([
        'http' => ['timeout' => 60, 'header' => "User-Agent: parkraumwende-source-check\r\n"],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return ['status' => 'unknown', 'detail' => 'CKAN-Abruf fehlgeschlagen (keine Antwort).'];
    }
    $data = json_decode($raw, true);
    if (!($data['success'] ?? false)) {
        $msg = $data['error']['message'] ?? 'unbekannter Fehler';
        return ['status' => 'unknown', 'detail' => "CKAN-Abruf fehlgeschlagen: {$msg}"];
    }
    $result = $data['result'];

    $csvUrl = null;
    foreach ($result['resources'] ?? [] as $res) {
        if (strtoupper($res['format'] ?? '') === 'CSV') {
            $csvUrl = $res['url'];
            break;
        }
    }
    $localFile = isset($src['files'][0]) ? __DIR__ . '/../' . $src['files'][0] : null;
    if (!$csvUrl || !$localFile || !is_file($localFile)) {
        return ['status' => 'unknown', 'detail' => 'Kein CSV im Portal oder keine lokale Datei zum Vergleichen.'];
    }

    $portalCsv = @file_get_contents($csvUrl, false, $ctx);
    if ($portalCsv === false || $portalCsv === '') {
        return ['status' => 'unknown', 'detail' => 'CSV-Download aus dem Geoportal fehlgeschlagen.'];
    }
    $portal = csv_content_hash($portalCsv);
    $local  = csv_content_hash(file_get_contents($localFile));
    unset($portalCsv);

    $differs    = $portal['hash'] !== $local['hash'];
    $prevPortal = $prev['portal_hash'] ?? null;

    return [
        'status'       => $differs ? 'changed' : 'ok',
        'portal_hash'  => $portal['hash'],
        'portal_rows'  => $portal['rows'],
        'local_rows'   => $local['rows'],
        'notify'       => $differs && $prevPortal !== $portal['hash'],
        'detail'       => $differs
            ? "Portal-Daten weichen von unserer Kopie ab ({$portal['rows']} statt {$local['rows']} Zeilen)."
            : "Portal-Daten inhaltlich identisch mit unserer Kopie ({$local['rows']} Zeilen).",
    ];
}

/**
 * Zeitstempel-Check für CKAN-Quellen, deren lokale CSV aufbereitet ist (kein 1:1-Vergleich).
 */
function check_ckan_stamp(string $dataset, array $prev): array
{
    $url = 'https://opendata.muenchen.de/api/3/action/package_show?id=' . urlencode($dataset);
    $ctx = stream_context_create([
        'http' => ['timeout' => 20, 'header' => "User-Agent: parkraumwende-source-check\r\n"],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return ['status' => 'unknown', 'detail' => 'CKAN-Abruf fehlgeschlagen (keine Antwort).'];
    }
    $data = json_decode($raw, true);
    if (!($data['success'] ?? false)) {
        $msg = $data['error']['message'] ?? 'unbekannter Fehler';
        return ['status' => 'unknown', 'detail' => "CKAN-Abruf fehlgeschlagen: {$msg}"];
    }
    $stamps = [];
    foreach ($data['result']['resources'] ?? [] as $res) {
        $stamps[] = $res['last_modified'] ?? $res['created'] ?? null;
    }
    $stamps         = array_values(array_filter($stamps));
    $sourceModified = $stamps ? max($stamps) : ($data['result']['metadata_modified'] ?? null);
    $prevModified   = $prev['source_modified'] ?? null;
    $isChanged      = $prevModified !== null && $prevModified !== $sourceModified;

    return [
        'status'          => $isChanged ? 'changed' : 'ok',
        'source_modified' => $sourceModified,
        'notify'          => $isChanged,
        'detail'          => $isChanged
            ? 'Quelle wurde seit letzter Prüfung aktualisiert (laut resource last_modified/created).'
            : "Laut Portal zuletzt geändert am {$sourceModified}, keine Änderung seit letzter Prüfung.",
    ];
}

function check_heuristic(array $src, array $prev): array
{
    $localUpdated = $prev['local_updated'] ?? null;
    $turnus       = $src['turnus'] ?? '';

    $intervalDays = null;
    if (str_contains($turnus, '~5 Jahre')) {
        $intervalDays = 365 * 5;
    } elseif (str_contains($turnus, 'jährlich')) {
        $intervalDays = 365;
    }

    if (!$localUpdated || $intervalDays === null) {
        return [
            'status'        => 'manual',
            'local_updated' => $localUpdated,
            'detail'        => 'Kein automatischer Änderungscheck möglich (keine Live-API, kein fester Turnus). Turnus: ' . ($turnus ?: 'unbekannt'),
        ];
    }

    $ageDays = (int) floor((strtotime('today') - strtotime($localUpdated)) / 86400);
    $due     = $ageDays > $intervalDays;

    return [
        'status'        => $due ? 'check_due' : 'ok',
        'local_updated' => $localUpdated,
        'detail'        => $due
            ? "Seit {$ageDays} Tagen nicht aktualisiert, Turnus ist '{$turnus}' – Prüfung beim Original empfohlen."
            : "Zuletzt aktualisiert vor {$ageDays} Tagen, Turnus '{$turnus}' noch nicht erreicht.",
    ];
}
