# Catálogo de Ações da Extensão — versão em PHP

Busca das ações de extensão da UFRGS em andamento ou futuras, com filtros por
área temática, modalidade e coordenador, resultados ordenáveis e link para a
página oficial de cada ação no catálogo da PROREXT.

No ar em <https://www.inf.ufrgs.br/~rpribas/catalogo-extensao/>.

É uma reescrita em PHP do
[UFRGS-ExtensionActivitiesSearcher](https://github.com/elknoblich/UFRGS-ExtensionActivitiesSearcher),
de **Erick Larratéa Knoblich**, feito em C# / ASP.NET. A página do INF só roda
PHP, então o comportamento do app original foi reproduzido aqui:

- mesma fonte de dados: a API de dados abertos da UFRGS
  (`https://api.ufrgs.br/v2/dados-abertos/extensao/acoes`);
- mesmo filtro: só ações com período de realização completo que ainda não
  terminaram;
- mesma formatação dos textos, mesmos filtros e mesma ordenação;
- mesma página (HTML e o `css/site.css` do app original).

Com os mesmos dados, as duas versões mostram resultados idênticos (comparado
linha a linha em 2026-11-27, contra o commit `06d109a` do original).

A única adição é uma tela de carregamento ao consultar, ordenar ou limpar.

As datas de término vêm só da API. Ela não reflete as prorrogações registradas
na PROREXT, então ações prorrogadas somem da busca (por exemplo, o LoBoGames,
60135, que segue até 28/04/2028). O problema foi informado ao CPD. Uma versão
que conferia os períodos no catálogo da PROREXT ficou no commit `b1471e8` e foi
retirada para que a busca mostre os dados da API como são.

## Estrutura

```
index.php      página de consulta (formulário e tabela de resultados)
catalogo.php   busca na API, cache, filtros, formatação e ordenação
css/site.css   estilo do app original, sem alterações
publicar.py    envia os arquivos ao servidor do INF por SFTP
cache/         (só no servidor, criada pelo PHP) catalogo.json e o lock
```

## Como funciona

O app original mantém o catálogo na memória de um processo que fica rodando.
Na hospedagem de PHP cada requisição é independente, então:

1. Na primeira visita, `catalogo.php` baixa as ações da API (5 páginas de até
   8000 ações), fica só com as atuais e futuras e grava `cache/catalogo.json`.
   Isso leva alguns segundos.
2. As visitas seguintes leem o cache. Quando ele passa de 7 dias (o mesmo
   intervalo do original), a próxima visita o renova. Se a API falhar, o cache
   antigo continua sendo usado.
3. A cada visita, as ações que já terminaram desde a última renovação são
   descartadas.

Detalhes do servidor do INF que motivaram escolhas no código:

- não há cURL e o `file_get_contents` de URLs é bloqueado, mas conexões TLS
  são permitidas: a API é chamada por socket (`stream_socket_client`);
- o PHP roda como o dono da conta, então pode gravar `cache/` sem deixar a
  pasta aberta para todos.

Para forçar a renovação, apague `cache/catalogo.json` no servidor.

## Publicar

Requer Python 3 e o cliente `sftp` do OpenSSH, com a chave SSH da conta
cadastrada em `html.inf.ufrgs.br` (veja o README do
[superapp-lobogames](https://github.com/grkremer/superapp-lobogames)).

```bash
python publicar.py --simular
python publicar.py
```

## Créditos

- **App original** (ideia, regras e layout): Erick Larratéa Knoblich —
  [elknoblich/UFRGS-ExtensionActivitiesSearcher](https://github.com/elknoblich/UFRGS-ExtensionActivitiesSearcher).
- **Versão em PHP**: Gustavo Kremer, doutorando no INF/UFRGS.
- Hospedado na página do Prof. Renato Perez Ribas (INF/UFRGS).
- Dados: [dados abertos da UFRGS](https://api.ufrgs.br).
