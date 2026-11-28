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
 * espera a API, ~15 s). Se a API falhar, continua usando o cache antigo.
 */

const API_HOST = 'api.ufrgs.br';
const API_PATH = '/v2/dados-abertos/extensao/acoes';
const PAGE_SIZE = 8000;
const USER_AGENT = 'UfrgsExtensionActivitiesSearcher/1.0 (php)';
const REFRESH_SECONDS = 7 * 24 * 3600;
const CACHE_DIR = __DIR__ . '/cache';
const CACHE_FILE = CACHE_DIR . '/catalogo.json';
const LOCK_FILE = CACHE_DIR . '/catalogo.lock';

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
 * em chunks.
 */
function api_get(string $pathAndQuery): array
{
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $sock = @stream_socket_client('tls://' . API_HOST . ':443', $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $ctx);
    if ($sock === false) {
        throw new RuntimeException("não foi possível conectar a " . API_HOST . " ($errstr)");
    }
    stream_set_timeout($sock, 90);
    fwrite($sock, "GET $pathAndQuery HTTP/1.0\r\nHost: " . API_HOST . "\r\nUser-Agent: " . USER_AGENT
        . "\r\nAccept: application/json\r\nConnection: close\r\n\r\n");
    $raw = stream_get_contents($sock);
    $meta = stream_get_meta_data($sock);
    fclose($sock);
    if ($raw === false || $meta['timed_out']) {
        throw new RuntimeException('tempo esgotado esperando a API');
    }
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    if (!preg_match('#^HTTP/\S+\s+(\d+)#', $head, $m) || $m[1] !== '200') {
        throw new RuntimeException('a API respondeu ' . strtok($head, "\r\n"));
    }
    return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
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
    $today = date('Y-m-d');
    $activities = [];
    foreach (fetch_all() as $item) {
        $start = parse_date($item['DataInicio'] ?? null);
        $end = parse_date($item['DataFim'] ?? null);
        if ($start === null || $end === null || $end < $today) {
            continue; // sem período completo, ou já terminou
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
    return is_array($c) && isset($c['activities']) ? $c : null;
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

/** Ações ainda não terminadas hoje (o cache pode ter até 7 dias). */
function current_activities(array $catalog): array
{
    $today = date('Y-m-d');
    return array_values(array_filter($catalog['activities'], fn ($a) => $a['end'] >= $today));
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
