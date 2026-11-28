<?php
declare(strict_types=1);

// Página de consulta: equivale a Views/ExtensionActivities/Index.cshtml do app
// original em C#. A busca é feita quando a URL traz SortBy (o formulário e os
// cabeçalhos da tabela sempre mandam), como a rota /ExtensionActivities/Search.

require __DIR__ . '/catalogo.php';

date_default_timezone_set('America/Sao_Paulo');

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

function param(string $name): string
{
    $v = $_GET[$name] ?? '';
    return is_string($v) ? trim($v) : '';
}

$searched = isset($_GET['SortBy']);
$q = [
    'ThematicArea' => param('ThematicArea'),
    'Modality' => param('Modality'),
    'Coordinator' => param('Coordinator'),
    'SortBy' => in_array(param('SortBy'), SORT_KEYS, true) ? param('SortBy') : 'Code',
    'SortDescending' => strcasecmp(param('SortDescending'), 'true') === 0,
];

$error = null;
$items = [];
$areas = $modalities = $coordinators = [];
$catalog = null;
try {
    $catalog = load_catalog();
    $current = current_activities($catalog, read_details());
    $areas = distinct_ordered(array_column($current, 'area'));
    $modalities = distinct_ordered(array_column($current, 'modality'));
    $coordinators = distinct_ordered(array_column($current, 'coordinator'));
    if ($searched) {
        $items = apply_filters($current, $q);
    }
} catch (Throwable $e) {
    $error = 'Falha ao consultar a API da UFRGS: ' . $e->getMessage();
}

function options(array $values, string $selected): string
{
    $out = '<option value="">—</option>';
    $selKey = key_of($selected);
    foreach ($values as $v) {
        $sel = $selected !== '' && key_of($v) === $selKey ? ' selected' : '';
        $out .= '<option value="' . h($v) . '"' . $sel . '>' . h(title_case($v)) . '</option>';
    }
    return $out;
}

function sort_mark(array $q, string $col): string
{
    return $q['SortBy'] === $col ? ($q['SortDescending'] ? ' ▼' : ' ▲') : ' ▾';
}

function sort_url(array $q, string $col): string
{
    return '?' . http_build_query([
        'ThematicArea' => $q['ThematicArea'],
        'Modality' => $q['Modality'],
        'Coordinator' => $q['Coordinator'],
        'SortBy' => $col,
        'SortDescending' => $q['SortBy'] === $col && !$q['SortDescending'] ? 'True' : 'False',
    ]);
}

function br_date(string $iso): string
{
    [$y, $m, $d] = explode('-', $iso);
    return "$d/$m/$y";
}

$headers = [
    'Code' => 'Código', 'Title' => 'Título', 'ThematicArea' => 'Área Temática',
    'Modality' => 'Modalidade', 'Coordinator' => 'Coordenador', 'Period' => 'Período de Realização',
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Consultar — Catálogo de Ações da Extensão</title>
    <link rel="stylesheet" href="css/site.css?v=<?= h((string) @filemtime(__DIR__ . '/css/site.css')) ?>" />
    <style>
        .site-footer { max-width: 1180px; margin: 0 auto; padding: 8px 20px 32px; color: #5b6b7a; font-size: 13px; }
        .site-footer a { color: inherit; }
        /* Tela de carregamento: aparece ao consultar, ordenar ou limpar */
        .loading {
            position: fixed; inset: 0; z-index: 1000;
            display: flex; align-items: center; justify-content: center;
            background: rgba(240, 244, 248, .82);
            opacity: 0; visibility: hidden; transition: opacity .15s ease .15s, visibility 0s linear .3s;
        }
        .loading.on { opacity: 1; visibility: visible; transition: opacity .15s ease .15s; }
        .loading-box {
            display: flex; align-items: center; gap: 14px;
            padding: 18px 26px; border-radius: 6px;
            background: #fff; border: 1px solid #c8d3de; box-shadow: 0 6px 24px rgba(30, 60, 90, .18);
            color: #23415e; font-size: 15px;
        }
        .loading-spin {
            width: 26px; height: 26px; border-radius: 50%;
            border: 3px solid #c8d3de; border-top-color: #4a82b4;
            animation: girar .8s linear infinite;
        }
        @keyframes girar { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .loading-spin { animation-duration: 2.4s; } }
    </style>
</head>
<body>
    <header class="site-header">
        <div class="brand-block">
            <div class="brand-sigla">UFRGS</div>
            <div class="brand-university">Universidade Federal do Rio Grande do Sul</div>
        </div>
        <div class="brand-prorext">
            <strong>PRÓ-REITORIA DE EXTENSÃO</strong>
            <div class="catalog-title">Catálogo de Ações da Extensão</div>
        </div>
    </header>
    <main class="content">
<section class="panel">
    <h1>Selecione os parâmetros pelos quais deseja pesquisar:</h1>
    <?php if ($error !== null): ?>
        <div class="alert"><?= h($error) ?></div>
    <?php endif; ?>
    <form method="get" action="./" class="catalog-form" id="searchForm">
        <input type="hidden" name="SortBy" value="<?= h($q['SortBy']) ?>" />
        <input type="hidden" name="SortDescending" value="<?= $q['SortDescending'] ? 'True' : 'False' ?>" />
        <div class="field">
            <label for="ThematicArea">Área Temática:</label>
            <select id="ThematicArea" name="ThematicArea"><?= options($areas, $q['ThematicArea']) ?></select>
        </div>
        <div class="field">
            <label for="Modality">Modalidade:</label>
            <select id="Modality" name="Modality"><?= options($modalities, $q['Modality']) ?></select>
        </div>
        <div class="field">
            <label for="Coordinator">Coordenador:</label>
            <select id="Coordinator" name="Coordinator"><?= options($coordinators, $q['Coordinator']) ?></select>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-primary">Consultar</button>
            <a class="btn-secondary" href="./">Limpar</a>
        </div>
    </form>
</section>
<?php if ($searched && $error === null): ?>
    <section class="panel results">
        <h2>Resultados:</h2>
        <?php if (count($items) === 0): ?>
            <p>Nenhuma ação corresponde aos filtros informados.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="catalog-table">
                    <thead>
                        <tr>
                        <?php foreach ($headers as $col => $label): ?>
                            <th><a class="sort-link" href="<?= h(sort_url($q, $col)) ?>"><?= h($label . sort_mark($q, $col)) ?></a></th>
                        <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $a): ?>
                        <tr>
                            <td class="code-cell">
                                <a class="code-link"
                                   href="https://www1.ufrgs.br/extensao/catalogo/vis_acao.php?CodAcaoExtensao=<?= h(rawurlencode($a['code'])) ?>"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   title="Ver detalhes no catálogo da UFRGS"><?= h($a['code']) ?></a>
                            </td>
                            <td><?= h(title_case($a['title'])) ?></td>
                            <td class="area-cell"><?= h(title_case($a['area'])) ?></td>
                            <td><?= h(title_case($a['modality'])) ?></td>
                            <td><?= h(title_case($a['coordinator'])) ?></td>
                            <td class="period-cell"><?= h(br_date($a['start']) . ' - ' . br_date($a['end'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
    </main>
    <footer class="site-footer">
        Desenvolvido por Erick Larratéa Knoblich
        (<a href="https://github.com/elknoblich/UFRGS-ExtensionActivitiesSearcher" rel="noopener">código-fonte</a>),
        com dados abertos da UFRGS e períodos conferidos no catálogo da PROREXT.
        Versão em PHP para a página do INF: Gustavo Kremer.
    </footer>
    <div class="loading" id="loading" role="status" aria-live="polite" aria-hidden="true">
        <div class="loading-box"><div class="loading-spin" aria-hidden="true"></div><span>Carregando ações…</span></div>
    </div>
    <script>
        (function () {
            var el = document.getElementById('loading');
            function mostrar() { el.classList.add('on'); el.setAttribute('aria-hidden', 'false'); }
            document.getElementById('searchForm').addEventListener('submit', mostrar);
            document.addEventListener('click', function (e) {
                var a = e.target.closest && e.target.closest('a.sort-link, a.btn-secondary');
                if (a && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.button === 0) mostrar();
            });
            // ao voltar pelo histórico, a página pode vir do cache com a tela ligada
            window.addEventListener('pageshow', function () { el.classList.remove('on'); el.setAttribute('aria-hidden', 'true'); });
        })();
    </script>
</body>
</html>
<?php
// Depois de entregar a página: confere na PROREXT um lote das ações que a API
// dá como encerradas (veja verify_details em catalogo.php).
if ($catalog !== null && pending_details($catalog, read_details()) !== []) {
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        verify_details($catalog);
    }
}
