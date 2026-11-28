<?php
declare(strict_types=1);

/*
 * Versão em PHP do UFRGS-ExtensionActivitiesSearcher, de Erick Larratéa
 * Knoblich (https://github.com/elknoblich/UFRGS-ExtensionActivitiesSearcher),
 * para hospedagem que só tem PHP (página pessoal do INF/UFRGS). Segue as
 * regras do app original em C#: mesma fonte de dados, mesmo filtro de ações
 * atuais e futuras, mesma formatação e ordenação.
 *
 * Em vez de manter o catálogo na memória de um processo, guarda-o em
 * cache/catalogo.json e o renova a cada 7 dias (o primeiro acesso depois disso
 * espera a API, alguns segundos). Se a API falhar, continua usando o cache
 * antigo.
 *
 * Diferença em relação ao original: a API de dados abertos tem datas de
 * término desatualizadas (ações prorrogadas continuam com a data antiga). Por
 * isso as ações que a API dá como encerradas nos últimos JANELA_DIAS dias são
 * conferidas na página de detalhe do catálogo da PROREXT, que tem o período
 * atual. A conferência roda depois que a página já foi entregue ao visitante
 * (fastcgi_finish_request), em lotes, e o resultado fica em
 * cache/detalhes.json, reconferido a cada 7 dias.
 */

const API_HOST = 'api.ufrgs.br';
const API_PATH = '/v2/dados-abertos/extensao/acoes';
const PAGE_SIZE = 8000;
const USER_AGENT = 'UfrgsExtensionActivitiesSearcher/1.0 (php; INF/UFRGS)';
const REFRESH_SECONDS = 7 * 24 * 3600;
const CACHE_VERSION = 2;
const CACHE_DIR = __DIR__ . '/cache';
const CACHE_FILE = CACHE_DIR . '/catalogo.json';
const LOCK_FILE = CACHE_DIR . '/catalogo.lock';

const PROREXT_HOST = 'www1.ufrgs.br';
const PROREXT_DETAIL_PATH = '/extensao/catalogo/vis_acao.php?CodAcaoExtensao=';
const JANELA_DIAS = 365;            // quanto tempo depois do fim (pela API) ainda conferir
const DETAILS_FILE = CACHE_DIR . '/detalhes.json';
const DETAILS_LOCK = CACHE_DIR . '/detalhes.lock';
const DETAILS_BUDGET_SECONDS = 90;  // por lote, depois de entregar a página
const DETAILS_PAUSE_US = 100000;    // 0,1 s entre consultas, para não sobrecarregar a PROREXT

const SMALL_WORDS = [
    'e', 'ou', 'de', 'da', 'do', 'das', 'dos',
    'em', 'na', 'no', 'nas', 'nos',
    'a', 'o', 'as', 'os',
    'para', 'por', 'com', 'sem', 'sob', 'sobre',
    'entre', 'até', 'mas', 'nem',
    'à', 'ao', 'às', 'aos',
];

const SORT_KEYS = ['Code', 'Title', 'ThematicArea', 'Modality', 'Coordinator', 'Period'];

/* ---------- API ---------- */

/**
 * GET em HTTPS por socket: o servidor do INF não tem cURL e não permite
 * file_get_contents de URLs, mas abre conexões TLS. HTTP/1.0 evita resposta
 * em chunks. Devolve o corpo; lança exceção se o status não for 200.
 */
function https_get(string $host, string $pathAndQuery, string $accept, int $timeout = 90): string
{
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $sock = @stream_socket_client("tls://$host:443", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $ctx);
    if ($sock === false) {
        throw new RuntimeException("não foi possível conectar a $host ($errstr)");
    }
    stream_set_timeout($sock, $timeout);
    fwrite($sock, "GET $pathAndQuery HTTP/1.0\r\nHost: $host\r\nUser-Agent: " . USER_AGENT
        . "\r\nAccept: $accept\r\nConnection: close\r\n\r\n");
    $raw = stream_get_contents($sock);
    $meta = stream_get_meta_data($sock);
    fclose($sock);
    if ($raw === false || $meta['timed_out']) {
        throw new RuntimeException("tempo esgotado esperando $host");
    }
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    if (!preg_match('#^HTTP/\S+\s+(\d+)#', $head, $m) || $m[1] !== '200') {
        throw new RuntimeException("$host respondeu " . strtok($head, "\r\n"));
    }
    return $body;
}

function api_get(string $pathAndQuery): array
{
    return json_decode(https_get(API_HOST, $pathAndQuery, 'application/json'), true, 512, JSON_THROW_ON_ERROR);
}

function fetch_all(): array
{
    $items = [];
    for ($page = 1; ; $page++) {
        $payload = api_get(API_PATH . '?per-page=' . PAGE_SIZE . '&page=' . $page);
        $data = $payload['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('Empty response from UFRGS API.');
        }
        array_push($items, ...($data['items'] ?? []));
        $pageCount = (int) ($data['_meta']['pageCount'] ?? 1);
        if ($page >= $pageCount) {
            return $items;
        }
    }
}

/* ---------- texto ---------- */

function parse_date(?string $value): ?string
{
    if ($value === null || strlen(trim($value)) < 10) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
    return $d === false ? null : $d->format('Y-m-d');
}

/** Chave sem acentos e em minúsculas (comparação "IgnoreCase | IgnoreNonSpace"). */
function key_of(?string $value): string
{
    static $map = null;
    $map ??= array_combine(
        mb_str_split('áàâãäåçéèêëíìîïñóòôõöúùûüýÿÁÀÂÃÄÅÇÉÈÊËÍÌÎÏÑÓÒÔÕÖÚÙÛÜÝ'),
        mb_str_split('aaaaaaceeeeiiiinooooouuuuyyAAAAAACEEEEIIIINOOOOOUUUUY')
    );
    return mb_strtolower(strtr((string) $value, $map), 'UTF-8');
}

function compare_pt(string $a, string $b): int
{
    static $collator = null;
    if ($collator === null && class_exists('Collator')) {
        $collator = new Collator('pt_BR');
        $collator->setStrength(Collator::PRIMARY); // ignora maiúsculas e acentos
    }
    return $collator ? (int) $collator->compare($a, $b) : strcmp(key_of($a), key_of($b));
}

/** Como ToTitleCase do app em C#: palavras pequenas ficam minúsculas, menos a primeira. */
function title_case(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return (string) $value;
    }
    $parts = preg_split('/(\s+)/u', mb_strtolower($value, 'UTF-8'), -1, PREG_SPLIT_DELIM_CAPTURE);
    $seenWord = false;
    foreach ($parts as $i => $part) {
        if (trim($part) === '') {
            continue;
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $part);
        if (!$seenWord || !in_array($letters, SMALL_WORDS, true)) {
            // Como o TextInfo.ToTitleCase do .NET: maiúscula na primeira letra
            // depois de qualquer não-letra ("...e" -> "...E", "7a." -> "7A."),
            // menos depois de apóstrofo.
            $parts[$i] = preg_replace_callback(
                "/(?<![\\p{L}'’])\\p{L}/u",
                fn ($m) => mb_strtoupper($m[0], 'UTF-8'),
                $part
            );
        }
        $seenWord = true;
    }
    return implode('', $parts);
}

function distinct_ordered(array $values): array
{
    $seen = [];
    foreach ($values as $v) {
        if (trim((string) $v) !== '' && !isset($seen[key_of($v)])) {
            $seen[key_of($v)] = $v;
        }
    }
    $out = array_values($seen);
    usort($out, 'compare_pt');
    return $out;
}

/* ---------- catálogo ---------- */

function build_catalog(): array
{
    // Guarda também as que a API dá como encerradas há até JANELA_DIAS dias:
    // podem ter sido prorrogadas (veja verify_details).
    $limit = date('Y-m-d', strtotime('-' . JANELA_DIAS . ' days'));
    $activities = [];
    foreach (fetch_all() as $item) {
        $start = parse_date($item['DataInicio'] ?? null);
        $end = parse_date($item['DataFim'] ?? null);
        if ($start === null || $end === null || $end < $limit) {
            continue; // sem período completo, ou encerrada há muito tempo
        }
        $activities[] = [
            'code' => (string) ($item['CodAcaoExtensao'] ?? ''),
            'title' => (string) ($item['Titulo'] ?? ''),
            'area' => (string) ($item['AreaTematica'] ?? ''),
            'modality' => (string) ($item['Modalidade'] ?? ''),
            'coordinator' => (string) ($item['Coordenador'] ?? ''),
            'start' => $start,
            'end' => $end,
        ];
    }
    return [
        'version' => CACHE_VERSION,
        'generated_at' => time(),
        'activities' => $activities,
    ];
}

function save_catalog(array $catalog): void
{
    if (!is_dir(CACHE_DIR)) {
        mkdir(CACHE_DIR, 0755, true);
    }
    $tmp = CACHE_FILE . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    chmod($tmp, 0644);
    rename($tmp, CACHE_FILE);
}

function read_cache(): ?array
{
    if (!is_file(CACHE_FILE)) {
        return null;
    }
    $c = json_decode((string) file_get_contents(CACHE_FILE), true);
    return is_array($c) && isset($c['activities']) && ($c['version'] ?? 1) === CACHE_VERSION ? $c : null;
}

/** Catálogo atual: do cache, renovado se tiver mais de 7 dias. */
function load_catalog(): array
{
    $cache = read_cache();
    if ($cache !== null && time() - (int) $cache['generated_at'] < REFRESH_SECONDS) {
        return $cache;
    }
    if (!is_dir(CACHE_DIR)) {
        mkdir(CACHE_DIR, 0755, true);
    }
    $lock = fopen(LOCK_FILE, 'c');
    // Com cache antigo, só quem conseguir o lock renova; os outros usam o antigo.
    if (!flock($lock, $cache === null ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return $cache;
    }
    try {
        $fresh = read_cache(); // outro processo pode ter renovado enquanto esperávamos
        if ($fresh !== null && time() - (int) $fresh['generated_at'] < REFRESH_SECONDS) {
            return $fresh;
        }
        set_time_limit(115);
        try {
            $catalog = build_catalog();
            save_catalog($catalog);
            return $catalog;
        } catch (Throwable $e) {
            if ($cache !== null) {
                error_log('catalogo-extensao: falha ao renovar, usando cache antigo: ' . $e->getMessage());
                return $cache;
            }
            throw $e;
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Ações ainda não terminadas hoje (o cache pode ter até 7 dias), com o período
 * conferido na PROREXT no lugar do da API, quando houver.
 */
function current_activities(array $catalog, array $details): array
{
    $today = date('Y-m-d');
    $out = [];
    foreach ($catalog['activities'] as $a) {
        $d = $details[$a['code']] ?? null;
        if (isset($d['start'], $d['end'])) {
            $a['start'] = $d['start'];
            $a['end'] = $d['end'];
        }
        if ($a['end'] >= $today) {
            $out[] = $a;
        }
    }
    return $out;
}

/* ---------- conferência na PROREXT ---------- */

function read_details(): array
{
    if (!is_file(DETAILS_FILE)) {
        return [];
    }
    $d = json_decode((string) file_get_contents(DETAILS_FILE), true);
    return is_array($d) ? $d : [];
}

function save_details(array $details): void
{
    $tmp = DETAILS_FILE . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    chmod($tmp, 0644);
    rename($tmp, DETAILS_FILE);
}

/** Período de realização na página de detalhe da PROREXT ("01/05/2026 a 28/04/2028"). */
function parse_detail_period(string $html): ?array
{
    // a página é ISO-8859-1 e põe &nbsp; antes da data: "<td>&nbsp;01/05/2026 a 28/04/2028</td>"
    $text = str_replace(['&nbsp;', '&#160;', "\xC2\xA0", "\xA0"], ' ', strip_tags($html));
    $text = preg_replace('/\s+/', ' ', $text);
    if (!preg_match('#Realiza\S*\s*:?\s*(\d\d)/(\d\d)/(\d{4})\s*a\s*(\d\d)/(\d\d)/(\d{4})#', $text, $m)) {
        return null;
    }
    $start = "$m[3]-$m[2]-$m[1]";
    $end = "$m[6]-$m[5]-$m[4]";
    return parse_date($start) && parse_date($end) ? ['start' => $start, 'end' => $end] : null;
}

/** Ações que a API dá como encerradas e que precisam ser (re)conferidas. */
function pending_details(array $catalog, array $details): array
{
    $today = date('Y-m-d');
    $pending = [];
    foreach ($catalog['activities'] as $a) {
        $d = $details[$a['code']] ?? [];
        // sem período reconhecido na página: tenta de novo no dia seguinte
        $interval = isset($d['end']) ? REFRESH_SECONDS : 24 * 3600;
        if ($a['end'] < $today && time() - (int) ($d['checked_at'] ?? 0) >= $interval) {
            $pending[] = $a['code'];
        }
    }
    return $pending;
}

/**
 * Confere um lote de ações na PROREXT, até DETAILS_BUDGET_SECONDS. Feita para
 * rodar depois de a página ser entregue; só um processo por vez.
 */
function verify_details(array $catalog): void
{
    $lock = fopen(DETAILS_LOCK, 'c');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }
    try {
        set_time_limit(DETAILS_BUDGET_SECONDS + 25);
        $details = read_details();
        $deadline = microtime(true) + DETAILS_BUDGET_SECONDS;
        $done = 0;
        foreach (pending_details($catalog, $details) as $code) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                $period = parse_detail_period(
                    https_get(PROREXT_HOST, PROREXT_DETAIL_PATH . rawurlencode($code), 'text/html', 30)
                );
                // sem período na página: fica a data da API, e reconfere na próxima semana
                $details[$code] = ($period ?? []) + ['checked_at' => time()];
            } catch (Throwable $e) {
                error_log("catalogo-extensao: falha ao conferir $code: " . $e->getMessage());
                break; // PROREXT fora do ar: tenta de novo numa próxima visita
            }
            if (++$done % 50 === 0) {
                save_details($details);
            }
            usleep(DETAILS_PAUSE_US);
        }
        if ($done > 0) {
            save_details($details);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/* ---------- busca ---------- */

function code_number(string $code): int
{
    return ctype_digit($code) ? (int) $code : PHP_INT_MAX;
}

function apply_filters(array $items, array $q): array
{
    if ($q['ThematicArea'] !== '') {
        $k = key_of($q['ThematicArea']);
        $items = array_filter($items, fn ($a) => str_contains(key_of($a['area']), $k));
    }
    if ($q['Modality'] !== '') {
        $k = key_of($q['Modality']);
        $items = array_filter($items, fn ($a) => str_contains(key_of($a['modality']), $k));
    }
    if ($q['Coordinator'] !== '') {
        $k = key_of($q['Coordinator']);
        $items = array_filter($items, fn ($a) => key_of($a['coordinator']) === $k);
    }
    $items = array_values($items);
    $desc = $q['SortDescending'];
    $field = ['Title' => 'title', 'ThematicArea' => 'area', 'Modality' => 'modality', 'Coordinator' => 'coordinator'][$q['SortBy']] ?? null;

    if ($field !== null) {
        $keys = [];
        foreach ($items as $i => $a) {
            $keys[$i] = title_case($a[$field]);
        }
        uksort($items, function ($i, $j) use ($keys, $items, $desc) {
            $c = compare_pt($keys[$i], $keys[$j]);
            return ($desc ? -$c : $c) ?: code_number($items[$i]['code']) <=> code_number($items[$j]['code']);
        });
    } elseif ($q['SortBy'] === 'Period') {
        usort($items, function ($a, $b) use ($desc) {
            $c = [$a['start'], $a['end']] <=> [$b['start'], $b['end']];
            return ($desc ? -$c : $c) ?: code_number($a['code']) <=> code_number($b['code']);
        });
    } else {
        usort($items, fn ($a, $b) => ($desc ? -1 : 1) * (code_number($a['code']) <=> code_number($b['code'])));
    }
    return array_values($items);
}
