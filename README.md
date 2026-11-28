# Catálogo de Ações da Extensão — versão em PHP

Busca das ações de extensão da UFRGS em andamento ou futuras, com filtros por
área temática, modalidade e coordenador, resultados ordenáveis e link para a
página oficial de cada ação no catálogo da PROREXT.

No ar em <https://www.inf.ufrgs.br/~rpribas/catalogo-extensao/>.

É uma reescrita em PHP do
[UFRGS-ExtensionActivitiesSearcher](https://github.com/elknoblich/UFRGS-ExtensionActivitiesSearcher),
de **Erick Larratéa Knoblich**, feito em C# / ASP.NET. A página do INF só roda
PHP, então o app foi reescrito aqui e passou a ser mantido neste repositório.
Da versão original ficaram:

- a fonte de dados: a API de dados abertos da UFRGS
  (`https://api.ufrgs.br/v2/dados-abertos/extensao/acoes`);
- o filtro: só ações com período de realização completo que ainda não
  terminaram;
- a formatação dos textos, os filtros e a ordenação;
- a página (HTML e o `css/site.css` do app original).

A primeira versão (commit `25df386`) mostrava resultados idênticos aos do
original, comparados linha a linha em 2026-11-27 contra o commit `06d109a`.

O que mudou depois:

- **períodos conferidos na PROREXT:** a API de dados abertos tem datas de
  término desatualizadas. Ações prorrogadas continuam com a data antiga e
  sumiam da busca, como o LoBoGames (60135): a API diz que terminou em
  31/07/2026, mas o catálogo da PROREXT mostra 01/05/2026 a 28/04/2028. Numa
  amostra, 35% das ações que a API dava como encerradas nos 6 meses anteriores
  ainda estavam em andamento. Por isso o período passou a vir da página de
  detalhe da PROREXT;
- **tela de carregamento** ao consultar, ordenar ou limpar.

## Estrutura

```
index.php      página de consulta (formulário e tabela de resultados)
catalogo.php   busca na API e na PROREXT, cache, filtros, formatação e ordenação
css/site.css   estilo do app original, sem alterações
publicar.py    envia os arquivos ao servidor do INF por SFTP
cache/         (só no servidor, criada pelo PHP)
  catalogo.json  ações da API (atuais, futuras e encerradas há até 1 ano)
  detalhes.json  períodos conferidos na PROREXT, por código de ação
```

## Como funciona

O app original mantém o catálogo na memória de um processo que fica rodando.
Na hospedagem de PHP cada requisição é independente, então:

1. Na primeira visita, `catalogo.php` baixa as ações da API (5 páginas de até
   8000 ações) e grava em `cache/catalogo.json` as atuais, as futuras e as que a
   API dá como encerradas há até 1 ano (`JANELA_DIAS`). Isso leva alguns
   segundos.
2. As visitas seguintes leem o cache. Quando ele passa de 7 dias (o mesmo
   intervalo do original), a próxima visita o renova. Se a API falhar, o cache
   antigo continua sendo usado.
3. Depois de entregar a página ao visitante (`fastcgi_finish_request`), o PHP
   confere na página de detalhe da PROREXT (`vis_acao.php`) um lote das ações
   que a API dá como encerradas, por até 90 s, com uma pausa de 0,1 s entre as
   consultas. O período encontrado vai para `cache/detalhes.json` e é
   reconferido a cada 7 dias. Ninguém espera por isso: as primeiras visitas
   depois de publicar vão completando a conferência (cerca de 1.700 ações).
4. A cada visita, vale o período da PROREXT quando já foi conferido, senão o da
   API, e só aparecem as ações que ainda não terminaram.

Limitações: ações que a API dá como encerradas há mais de 1 ano não são
conferidas, e as que a API dá como em andamento não são reconferidas (se a
PROREXT encurtou o prazo, vale a data da API).

Detalhes do servidor do INF que motivaram escolhas no código:

- não há cURL e o `file_get_contents` de URLs é bloqueado, mas conexões TLS
  são permitidas: a API e a PROREXT são chamadas por socket
  (`stream_socket_client`);
- o PHP roda em PHP-FPM, que permite continuar trabalhando depois de enviar a
  resposta (`fastcgi_finish_request`);
- o PHP roda como o dono da conta, então pode gravar `cache/` sem deixar a
  pasta aberta para todos.

Para forçar a renovação, apague `cache/catalogo.json` (e `cache/detalhes.json`,
para reconferir tudo na PROREXT) no servidor.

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
