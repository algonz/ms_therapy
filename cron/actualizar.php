<?php
/**
 * Actualizador de estudios sobre esclerosis múltiple.
 * Fuentes: PubMed (E-utilities) y ClinicalTrials.gov (API v2).
 * Uso recomendado: cron de servidor (consola) -> php8.x /ruta/cron/actualizar.php  (recopila y traduce todo).
 * Alternativa:      llamada HTTP con ?token=XXXX (cron del panel de IONOS, cortado a 60 s): recopila solo si
 *                   han pasado intervalo_dias y traduce por tandas. Añadir &forzar=1 para forzar.
 */
declare(strict_types=1);
set_time_limit(120);
ignore_user_abort(true); // si el servicio que llama por URL corta la conexión, la tarea termina igualmente
ini_set('memory_limit', '256M');
date_default_timezone_set('Europe/Madrid');

// Consola: PHP-CLI, o PHP-CGI lanzado desde una terminal/cron (IONOS: /usr/bin/php8.x). Una petición web siempre trae REQUEST_METHOD.
$cli = (PHP_SAPI === 'cli') || !isset($_SERVER['REQUEST_METHOD']);
$cfg = require __DIR__ . '/config.php';
// Variables de entorno (Docker, GitHub Actions, etc.): evitan guardar claves en config.php
foreach (['deepl_api_key' => 'EM_DEEPL_API_KEY', 'contacto_email' => 'EM_CONTACTO_EMAIL', 'token_web' => 'EM_TOKEN_WEB'] as $clave => $var) {
    $v = getenv($var);
    if ($v !== false && $v !== '') $cfg[$clave] = $v;
}
if ($cli) { // En consola no hay corte de 60 s: traduce todo lo pendiente en una sola ejecución
    $cfg['presupuesto_seg'] = 240;
    $cfg['max_traducciones_por_llamada'] = 1000;
}
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    $t = (string)($cfg['token_web'] ?? '');
    if ($t === '' || !hash_equals($t, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit("Acceso denegado\n");
    }
}

$dataFile = dirname(__DIR__) . '/data/estudios.json';
$logFile  = __DIR__ . '/actualizar.log';
if (is_file($logFile) && filesize($logFile) > 100000) @unlink($logFile);

function logmsg(string $m): void {
    global $logFile;
    $l = '[' . date('Y-m-d H:i:s') . '] ' . $m . "\n";
    @file_put_contents($logFile, $l, FILE_APPEND);
    echo $l;
}

function http_get(string $url, array $headers = []): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'em-info-web/1.0', CURLOPT_HTTPHEADER => $headers,
    ]);
    $r = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($r === false || $code >= 400) { logmsg("HTTP $code en $url"); return null; }
    return (string)$r;
}

/* ---------- Clasificación por reglas ---------- */
function contiene(string $t, array $claves): bool {
    foreach ($claves as $c) if (strpos($t, $c) !== false) return true;
    return false;
}
function clasificar(string $texto): array {
    $t = mb_strtolower($texto);
    $tipos = [];
    if (contiene($t, ['primary progressive', 'ppms', 'primary-progressive'])) $tipos[] = 'PP';
    if (contiene($t, ['secondary progressive', 'spms', 'secondary-progressive'])) $tipos[] = 'SP';
    if (contiene($t, ['relapsing', 'rrms', 'remitting'])) $tipos[] = 'RR';
    if (contiene($t, ['clinically isolated', 'radiologically isolated', ' cis ', 'first demyelinating'])) $tipos[] = 'CIS';
    if (contiene($t, ['progressive multiple sclerosis', 'progressive ms']) && !in_array('PP', $tipos) && !in_array('SP', $tipos)) { $tipos[] = 'PP'; $tipos[] = 'SP'; }
    $tipos = array_values(array_unique($tipos));

    $temas = [];
    $reglas = [
        'btk' => ['btk', 'bruton', 'tolebrutinib', 'evobrutinib', 'fenebrutinib', 'remibrutinib', 'frexalimab'],
        'remielinizacion' => ['remyelinat', 'myelin repair', 'neuroprotect', 'clemastine', 'opicinumab'],
        'celulas_madre' => ['stem cell', 'hsct', 'transplant', 'ahsct', 'mesenchymal'],
        'rehabilitacion' => ['rehabilitat', 'exercise', 'physiotherap', 'physical therapy', 'training', 'virtual reality'],
        'sintomas' => ['fatigue', 'spasticity', 'pain', 'bladder', 'cognitive', 'depression', 'gait', 'walking', 'tremor', 'symptomatic'],
        'biomarcadores' => ['biomarker', 'neurofilament', 'nfl', 'mri ', 'magnetic resonance', 'diagnos', 'optical coherence', 'oct '],
        'embarazo' => ['pregnan', 'breastfeed', 'fertility', 'postpartum'],
        'pediatrica' => ['pediatric', 'paediatric', 'children', 'adolescent'],
        'vitamina_d_dieta' => ['vitamin d', 'diet', 'nutrition', 'obesity', 'smoking', 'microbiome', 'gut'],
        'vacunas_infecciones' => ['vaccin', 'covid', 'infection', 'epstein-barr', 'ebv'],
        'seguridad' => ['adverse', 'safety', 'pml', 'leukoencephalopathy', 'hypogammaglobulin', 'lymphopenia', 'malignan'],
        'tratamiento' => ['disease-modifying', 'dmt', 'ocrelizumab', 'natalizumab', 'ofatumumab', 'cladribine', 'fingolimod', 'siponimod', 'ozanimod', 'ponesimod', 'interferon', 'glatiramer', 'teriflunomide', 'fumarate', 'alemtuzumab', 'rituximab', 'ublituximab', 'efficacy', 'treatment'],
    ];
    foreach ($reglas as $tema => $claves) if (contiene($t, $claves)) $temas[] = $tema;
    if (!$temas) $temas[] = 'otros';

    $mapa = [
        'interferon-beta-1a' => ['interferon beta-1a', 'ifn beta-1a', 'avonex', 'rebif'],
        'interferon-beta-1b' => ['interferon beta-1b', 'betaferon', 'extavia'],
        'peginterferon-beta-1a' => ['peginterferon', 'plegridy'],
        'acetato-glatiramero' => ['glatiramer', 'copaxone'],
        'teriflunomida' => ['teriflunomide', 'aubagio'],
        'dimetilfumarato' => ['dimethyl fumarate', 'tecfidera'],
        'diroximel-fumarato' => ['diroximel', 'vumerity'],
        'fingolimod' => ['fingolimod', 'gilenya'],
        'siponimod' => ['siponimod', 'mayzent'],
        'ozanimod' => ['ozanimod', 'zeposia'],
        'ponesimod' => ['ponesimod', 'ponvory'],
        'cladribina-oral' => ['cladribine', 'mavenclad'],
        'natalizumab' => ['natalizumab', 'tysabri'],
        'ocrelizumab' => ['ocrelizumab', 'ocrevus'],
        'ofatumumab' => ['ofatumumab', 'kesimpta'],
        'ublituximab' => ['ublituximab', 'briumvi'],
        'rituximab' => ['rituximab'],
        'alemtuzumab' => ['alemtuzumab', 'lemtrada'],
        'mitoxantrona' => ['mitoxantrone'],
        'tph-autologo' => ['autologous hematopoietic', 'ahsct', 'hsct', 'stem cell transplant'],
        'fampridina' => ['fampridine', 'dalfampridine', 'fampyra'],
        'nabiximoles' => ['nabiximols', 'sativex'],
    ];
    $farmacos = [];
    foreach ($mapa as $id => $claves) if (contiene($t, $claves)) $farmacos[] = $id;

    return ['tipo_em' => $tipos, 'tema' => $temas, 'farmacos' => $farmacos];
}

/* ---------- PubMed ---------- */
function buscar_pubmed(array $cfg): array {
    $base = $cfg['url_pubmed'] ?? 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/';
    $id = 'tool=em-info-web&email=' . rawurlencode((string)$cfg['contacto_email']);
    $term = '("multiple sclerosis"[MeSH Terms] OR "multiple sclerosis"[Title]) AND (therapy OR treatment OR trial OR efficacy OR safety OR rehabilitation OR biomarker)';
    $url = $base . 'esearch.fcgi?db=pubmed&retmode=json&retmax=' . (int)$cfg['max_pubmed']
         . '&datetype=pdat&reldate=' . (int)$cfg['dias_atras'] . '&sort=pub_date&term=' . rawurlencode($term) . '&' . $id;
    $r = http_get($url);
    if (!$r) return [];
    $ids = json_decode($r, true)['esearchresult']['idlist'] ?? [];
    logmsg('PubMed: ' . count($ids) . ' ids');
    $out = [];
    foreach (array_chunk($ids, 40) as $chunk) {
        usleep(400000); // límite de cortesía NCBI: máx. 3 consultas/s sin clave
        $x = http_get($base . 'efetch.fcgi?db=pubmed&retmode=xml&id=' . implode(',', $chunk) . '&' . $id);
        if (!$x) continue;
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($x);
        if (!$xml) continue;
        foreach ($xml->PubmedArticle as $a) {
            $c = $a->MedlineCitation; $art = $c->Article;
            $pmid = (string)$c->PMID;
            $titulo = trim(strip_tags($art->ArticleTitle->asXML() ?: ''));
            $resumen = '';
            if (isset($art->Abstract->AbstractText)) {
                foreach ($art->Abstract->AbstractText as $p) {
                    $lab = (string)$p['Label'];
                    $resumen .= ($lab ? $lab . ': ' : '') . trim(strip_tags($p->asXML())) . "\n";
                }
            }
            $doi = '';
            $pmc = '';
            foreach ($a->PubmedData->ArticleIdList->ArticleId ?? [] as $aid) {
                if ((string)$aid['IdType'] === 'doi') $doi = (string)$aid;
                if ((string)$aid['IdType'] === 'pmc' && preg_match('/^PMC\d+$/', (string)$aid)) $pmc = (string)$aid;
            }
            $anio = (string)($art->Journal->JournalIssue->PubDate->Year ?? '');
            if ($anio === '') { preg_match('/(20\d\d|19\d\d)/', (string)($art->Journal->JournalIssue->PubDate->MedlineDate ?? ''), $m); $anio = $m[1] ?? date('Y'); }
            $mes = (string)($art->Journal->JournalIssue->PubDate->Month ?? '');
            $fecha = $anio . ($mes && ctype_digit($mes) ? '-' . str_pad($mes, 2, '0', STR_PAD_LEFT) : '');
            $out[] = [
                'id' => 'pubmed:' . $pmid, 'fuente' => 'pubmed',
                'titulo_orig' => html_entity_decode($titulo), 'titulo_es' => null,
                'resumen_orig' => trim(html_entity_decode($resumen)), 'resumen_es' => null,
                'url' => 'https://pubmed.ncbi.nlm.nih.gov/' . $pmid . '/', 'doi' => $doi, 'pmc' => $pmc,
                'fecha' => $fecha, 'anio' => (int)$anio,
                'revista' => (string)($art->Journal->Title ?? ''),
                'fase' => null, 'estado' => null,
            ];
        }
    }
    return $out;
}

/* ---------- ClinicalTrials.gov ---------- */
function buscar_ensayos(array $cfg): array {
    $desde = date('Y-m-d', strtotime('-' . (int)$cfg['dias_atras'] . ' days'));
    $url = ($cfg['url_ctgov'] ?? 'https://clinicaltrials.gov/api/v2/studies') . '?query.cond=' . rawurlencode('multiple sclerosis')
         . '&filter.advanced=' . rawurlencode("AREA[LastUpdatePostDate]RANGE[$desde,MAX]")
         . '&sort=' . rawurlencode('LastUpdatePostDate:desc') . '&pageSize=' . (int)$cfg['max_ensayos'];
    $r = http_get($url);
    if (!$r) return [];
    $studies = json_decode($r, true)['studies'] ?? [];
    logmsg('ClinicalTrials.gov: ' . count($studies) . ' ensayos');
    $out = [];
    foreach ($studies as $s) {
        $p = $s['protocolSection'] ?? [];
        $nct = $p['identificationModule']['nctId'] ?? null;
        if (!$nct) continue;
        $fases = $p['designModule']['phases'] ?? [];
        $fase = $fases ? implode('/', array_map(fn($f) => str_replace('PHASE', 'Fase ', $f), $fases)) : null;
        if ($fase === 'NA') $fase = null;
        $fecha = $p['statusModule']['lastUpdatePostDateStruct']['date'] ?? '';
        $inter = [];
        foreach ($p['armsInterventionsModule']['interventions'] ?? [] as $i) $inter[] = $i['name'] ?? '';
        $resumen = trim(($p['descriptionModule']['briefSummary'] ?? ''));
        if ($inter) $resumen .= "\nIntervenciones: " . implode(', ', array_filter($inter));
        $out[] = [
            'id' => 'ctgov:' . $nct, 'fuente' => 'ctgov',
            'titulo_orig' => $p['identificationModule']['briefTitle'] ?? $nct, 'titulo_es' => null,
            'resumen_orig' => $resumen, 'resumen_es' => null,
            'url' => 'https://clinicaltrials.gov/study/' . $nct, 'doi' => '', 'pmc' => '',
            'fecha' => $fecha, 'anio' => (int)substr($fecha, 0, 4),
            'revista' => $p['sponsorCollaboratorsModule']['leadSponsor']['name'] ?? '',
            'fase' => $fase, 'estado' => $p['statusModule']['overallStatus'] ?? null,
        ];
    }
    return $out;
}

/* ---------- Traducción: DeepL Free + respaldo MyMemory ---------- */
// Devuelve array de textos traducidos, 'cuota' (HTTP 456), 'clave' (HTTP 403) o null (error puntual).
function deepl(array $cfg, array $textos) {
    $key = (string)$cfg['deepl_api_key'];
    $url = $cfg['url_deepl'] ?? ((substr($key, -3) === ':fx')
        ? 'https://api-free.deepl.com/v2/translate' : 'https://api.deepl.com/v2/translate');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['text' => array_values($textos), 'target_lang' => 'ES'], JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: DeepL-Auth-Key ' . $key],
    ]);
    $r = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 456) return 'cuota';
    if ($code === 403) return 'clave';
    if ($r === false || $code >= 400) { logmsg("DeepL falló (HTTP $code)"); return null; }
    $tr = json_decode((string)$r, true)['translations'] ?? null;
    if (!is_array($tr) || count($tr) !== count($textos)) return null;
    return array_map(fn($x) => (string)($x['text'] ?? ''), $tr);
}

// Solo para títulos cortos (límite de la API: ~500 bytes por consulta).
function mymemory(array $cfg, string $texto): ?string {
    if ($texto === '' || strlen($texto) > 480) return null;
    $base = $cfg['url_mymemory'] ?? 'https://api.mymemory.translated.net/get';
    $r = http_get($base . '?q=' . rawurlencode($texto) . '&langpair=' . rawurlencode('en|es')
        . '&de=' . rawurlencode((string)$cfg['contacto_email']));
    if (!$r) return null;
    $j = json_decode($r, true);
    $t = (string)($j['responseData']['translatedText'] ?? '');
    if ((int)($j['responseStatus'] ?? 0) !== 200 || $t === '' || stripos($t, 'MYMEMORY WARNING') !== false) return null;
    return html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/* ---------- Enlaces directos a la ficha técnica (CIMA, AEMPS) ---------- */
// Para cada medicamento con 'cima_nombre' (marca) consulta la API pública de CIMA y guarda el enlace
// directo a la ficha técnica en español. Si algo falla, la web usa un enlace de búsqueda como respaldo.
function resolver_fichas(array $cfg, array $meds): array {
    $base = $cfg['url_cima'] ?? 'https://cima.aemps.es/cima/rest/medicamentos';
    $out = [];
    foreach ($meds as $m) {
        $marca = (string)($m['cima_nombre'] ?? '');
        if ($marca === '' || restante() < 6) continue;
        $r = http_get($base . '?nombre=' . rawurlencode($marca) . '&comerc=1');
        if (!$r) continue;
        $res = json_decode($r, true)['resultados'] ?? [];
        foreach ($res as $x) {
            if (stripos((string)($x['nombre'] ?? ''), $marca) !== 0) continue;   // evita coincidencias ajenas
            foreach (($x['docs'] ?? []) as $d) {
                if ((int)($d['tipo'] ?? 0) !== 1) continue;                      // 1 = ficha técnica
                $url = (string)($d['urlHtml'] ?? $d['url'] ?? '');
                if (parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'cima.aemps.es') {
                    $out[$m['id']] = ['url' => $url, 'nombre' => (string)$x['nombre']];
                    break 2;
                }
            }
        }
        usleep(250000);
    }
    return $out;
}

/* ---------- Estado y utilidades ---------- */
$T0 = microtime(true);
function restante(): float { global $T0, $cfg; return (float)$cfg['presupuesto_seg'] - (microtime(true) - $T0); }

function guardar_json(string $ruta, array $datos): bool {
    $tmp = $ruta . '.tmp';
    if (file_put_contents($tmp, json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) === false) return false;
    @chmod($tmp, 0644); // legible por el servidor web aunque el umask del cron sea restrictivo
    return rename($tmp, $ruta);
}

function avisar(string $m): void { // en consola también por stderr: el cron lo envía por correo (MAILTO)
    logmsg($m);
    global $cli;
    if ($cli && ($f = @fopen('php://stderr', 'w'))) { fwrite($f, $m . "\n"); fclose($f); }
}

$estFile = __DIR__ . '/estado.json';
$estado = is_file($estFile) ? (json_decode((string)file_get_contents($estFile), true) ?: []) : [];
$estado += ['ultima_recopilacion' => null, 'mes' => null, 'chars_deepl' => 0, 'deepl_agotado' => false, 'aviso_80' => false, 'clave_hash' => null];
$hashClave = substr(sha1((string)$cfg['deepl_api_key']), 0, 10);
if ($estado['clave_hash'] !== $hashClave) { // clave nueva = cuota nueva
    $estado['clave_hash'] = $hashClave; $estado['chars_deepl'] = 0; $estado['deepl_agotado'] = false; $estado['aviso_80'] = false;
}
$mesActual = date('Y-m');
if (($cfg['cuota_deepl'] ?? 'total') === 'mensual' && $estado['mes'] !== $mesActual) {
    $estado['chars_deepl'] = 0; $estado['deepl_agotado'] = false; $estado['aviso_80'] = false;
}
$estado['mes'] = $mesActual;

/* ---------- Principal ---------- */
$forzar = $cli ? in_array('--forzar', $_SERVER['argv'] ?? [], true) : isset($_GET['forzar']);
$intervalo = (int)$cfg['intervalo_dias'] * 86400 - 3600; // 1 h de margen para llamadas diarias
// Desde consola manda el calendario del cron (p. ej. días 1 y 15); por web se respeta intervalo_dias.
$toca = $cli || $forzar || !$estado['ultima_recopilacion']
    || (time() - (int)strtotime((string)$estado['ultima_recopilacion'])) >= $intervalo;

logmsg('Inicio (' . ($toca ? 'recopilación + traducción pendiente' : 'solo traducción pendiente') . ')');

$actual = ['actualizado' => null, 'estudios' => []];
if (is_file($dataFile)) {
    $j = json_decode((string)file_get_contents($dataFile), true);
    if (is_array($j) && isset($j['estudios'])) $actual = $j;
}
$porId = [];
foreach ($actual['estudios'] as $e) $porId[$e['id']] = $e;

$anadidos = 0; $actualizados = 0;
if ($toca) {
    $nuevos = array_merge(buscar_pubmed($cfg), buscar_ensayos($cfg));
    if (!$nuevos) {
        logmsg('Sin resultados o error de red; se reintentará en la próxima llamada.');
    } else {
        foreach ($nuevos as $n) {
            $n = array_merge($n, clasificar($n['titulo_orig'] . ' ' . $n['resumen_orig']));
            if (isset($porId[$n['id']])) {
                $n['titulo_es'] = $porId[$n['id']]['titulo_es'] ?? null;
                $n['resumen_es'] = $porId[$n['id']]['resumen_es'] ?? null;
                $actualizados++;
            } else {
                $anadidos++;
            }
            $porId[$n['id']] = $n;
        }
        $estado['ultima_recopilacion'] = date('c');
    }
}

$lista = array_values($porId);
usort($lista, fn($a, $b) => strcmp((string)$b['fecha'], (string)$a['fecha']));
$lista = array_slice($lista, 0, 3000);

// Enlaces directos a fichas técnicas (se refrescan como mucho cada 20 días)
$medFile = dirname(__DIR__) . '/data/medicamentos.json';
$fichasFile = dirname(__DIR__) . '/data/fichas.json';
$fichas = is_file($fichasFile) ? (json_decode((string)file_get_contents($fichasFile), true) ?: []) : [];
$edadFichas = time() - (int)strtotime((string)($fichas['actualizado'] ?? '2000-01-01'));
if (is_file($medFile) && ($forzar || ($toca && $edadFichas > 20 * 86400) || !isset($fichas['fichas'])) && restante() > 25) {
    $meds = json_decode((string)file_get_contents($medFile), true)['medicamentos'] ?? [];
    $nuevas = resolver_fichas($cfg, $meds);
    if ($nuevas) {
        $fichas = ['actualizado' => date('Y-m-d'), 'fichas' => $nuevas + ($fichas['fichas'] ?? [])];
        guardar_json($fichasFile, $fichas);
        logmsg('Fichas técnicas CIMA resueltas: ' . count($nuevas) . ' de ' . count($meds));
    } else {
        logmsg('No se pudieron resolver fichas de CIMA (se usa el enlace de búsqueda como respaldo).');
    }
}

// Traducción de lo pendiente (lo más reciente primero), dentro del presupuesto de tiempo y de caracteres
$usaDeepl = trim((string)$cfg['deepl_api_key']) !== '';
$usaMM = !empty($cfg['mymemory_respaldo']);
$hechos = 0; $max = (int)$cfg['max_traducciones_por_llamada'];
$maxRes = (int)$cfg['max_chars_resumen'];                 // 0 = no traducir resúmenes con DeepL
$limite = (int)$cfg['limite_chars_deepl'];
$limRes = (int)($limite * (1 - (int)$cfg['reserva_titulos_pct'] / 100)); // por encima de esto, solo títulos
if ($usaDeepl || $usaMM) {
    foreach ($lista as &$e) {
        if ($hechos >= $max || restante() < 8) break;
        $dOk = $usaDeepl && !$estado['deepl_agotado'];
        $faltaTit = empty($e['titulo_es']);
        $orig = (string)($e['resumen_orig'] ?? '');
        $faltaRes = $orig !== '' && empty($e['resumen_es']) && $maxRes > 0 && $dOk && $estado['chars_deepl'] < $limRes;
        if (!$faltaTit && !$faltaRes) continue;

        $resumen = mb_substr($orig, 0, $maxRes);
        $recortado = mb_strlen($orig) > $maxRes;
        $hecho = false;

        if ($dOk) {
            $textos = []; $mapa = [];
            if ($faltaTit) { $mapa[] = 't'; $textos[] = (string)$e['titulo_orig']; }
            if ($faltaRes) {
                $costeT = array_sum(array_map('mb_strlen', $textos));
                if ($estado['chars_deepl'] + $costeT + mb_strlen($resumen) <= $limRes) { $mapa[] = 'r'; $textos[] = $resumen; }
            }
            if (!$textos) continue;
            $coste = array_sum(array_map('mb_strlen', $textos));
            if ($estado['chars_deepl'] + $coste > $limite) {
                $estado['deepl_agotado'] = true;
                avisar('DeepL: presupuesto de caracteres agotado (' . $estado['chars_deepl'] . ' de ' . $limite . '). Desde ahora solo se traducen títulos con MyMemory; los resúmenes quedan en idioma original. Para seguir con DeepL pon una clave nueva en config.php.');
            } else {
                $res = deepl($cfg, $textos);
                if ($res === 'cuota') { $estado['deepl_agotado'] = true; avisar('DeepL: la cuota de tu cuenta se ha agotado. Desde ahora solo se traducen títulos con MyMemory.'); }
                elseif ($res === 'clave') { $usaDeepl = false; logmsg('DeepL: clave no válida (revisa config.php).'); }
                elseif (is_array($res)) {
                    foreach ($mapa as $i => $campo) {
                        if ($campo === 't') $e['titulo_es'] = $res[$i];
                        else $e['resumen_es'] = $res[$i] . ($recortado ? ' […]' : '');
                    }
                    $estado['chars_deepl'] += $coste;
                    if (!$estado['aviso_80'] && $estado['chars_deepl'] >= 0.8 * $limite) {
                        $estado['aviso_80'] = true;
                        avisar('DeepL: has usado más del 80 % del presupuesto de caracteres (' . $estado['chars_deepl'] . ' de ' . $limite . ').');
                    }
                    $hecho = true;
                    usleep(150000);
                }
            }
        }
        if (!$hecho && $faltaTit && $usaMM && !($usaDeepl && !$estado['deepl_agotado'])) {
            $t = mymemory($cfg, (string)$e['titulo_orig']);
            if ($t !== null) { $e['titulo_es'] = $t; $hecho = true; usleep(300000); }
        }
        if ($hecho) $hechos++;
    }
    unset($e);
    logmsg("Traducciones realizadas en esta llamada: $hechos (caracteres DeepL usados: {$estado['chars_deepl']} de $limite)");
}

$pendientes = 0;
$dOk = $usaDeepl && !$estado['deepl_agotado'];
foreach ($lista as $e) {
    $o = (string)($e['resumen_orig'] ?? '');
    if (empty($e['titulo_es']) || ($o !== '' && empty($e['resumen_es']) && $maxRes > 0 && $dOk && $estado['chars_deepl'] < $limRes)) $pendientes++;
}

if ($toca || $hechos > 0 || !is_file($dataFile)) {
    $salida = ['actualizado' => date('Y-m-d'), 'estudios' => $lista];
    if (!guardar_json($dataFile, $salida)) { logmsg('ERROR al escribir ' . $dataFile . ' (revisa permisos de la carpeta data/)'); exit(1); }
}
if (!guardar_json($estFile, $estado)) logmsg('Aviso: no se pudo guardar estado.json (permisos de la carpeta cron/).');
logmsg("Fin: $anadidos nuevos, $actualizados actualizados, total " . count($lista) . ", pendientes de traducir: $pendientes");
