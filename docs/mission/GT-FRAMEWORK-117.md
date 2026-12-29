# GT-FRAMEWORK-117 — Correção na fronteira HTTP SAPI

## Retomada

- Base funcional da P2: `20f1939a2c67567cdc3786e2a0cdab790a5b6e30`. Reprodução sobre o checkout `19fd377`, que acrescentava apenas o relatório da P2.
- Correção funcional `dc4bbe32a6f97e7e52b872bc0b79bd83f5d1bdf0`, com regressão final `8c7fe62e863df2d8c1667baf0a1500fdf4dda0b6`. CI final 12/12.

## Causa e reprodução

A GT-FRAMEWORK-116 encontrou `POST /api/v1/items/validate` com corpo `{invalido` retornando `200 text/html` com stack trace via `php -S`. A nova regressão foi executada antes da correção em Windows com PHP 8.5.13 e reproduziu `200 text/html; charset=UTF-8` com stack trace. O testador mantém `APP_DEBUG=false` e habilita a exibição de erros do PHP no servidor de teste, para verificar que a aplicação intercepta a exceção em vez de depender dessa configuração.

`SapiRequestFactory::fromGlobals()` decodifica o JSON antes de invocar o kernel. A exceção da fábrica ficava fora do alcance de `JsonErrorMiddleware`.

## Correção

`ApiApplication::handleGlobals()` converte as exceções da adaptação SAPI em respostas JSON antes da emissão. A resposta usa `JsonResponder` e a mesma instância de cabeçalhos de segurança usada pelo kernel. A emissão fica fora do tratamento para evitar uma segunda tentativa após saída parcial. A biblioteca HTTP e as regras de autenticação, tokens e rate limiting permanecem intactas.

## Regressão real

`php vendor/bin/phpunit --filter SapiHttpEndToEndTest` inicializa SQLite descartável, emite uma credencial sintética com escopo `items:write` e inicia `php -S` em uma porta de loopback. As requisições passam por `public/index.php` e `fromGlobals()`.

| Cenário | Resultado observado |
|---|---|
| JSON malformado autenticado | 400 JSON, `bad_request` |
| JSON válido autenticado logo após o primeiro erro | 200 JSON, item válido e tenant da credencial |
| JSON válido sem credencial | 401 JSON, `unauthorized` |
| Corpo acima do limite SAPI de 2 MiB | 413 JSON, `payload_too_large` |
| Falha inesperada injetada apenas pelo servidor de teste | 500 JSON, `internal_error` |
| Nova requisição válida após os erros | 200 |

Os erros retornam `application/json; charset=utf-8`, a política de cabeçalhos `strictSameOrigin` e `Cache-Control: no-store`. A regressão verifica a ausência de HTML, stack trace e nomes internos.

## Homologação e parecer

- Local, Windows com PHP 8.5.13: 20 testes e 266 asserções. Lint de 46 arquivos, PHPStan máximo, Composer validate strict, Composer audit do lock sem advisories, cliente MCP Node, Code Audit e auditoria Git passaram.
- A [primeira CI](https://github.com/gouveatech/starter-kit-api-mcp/actions/runs/52599818151) passou no Ubuntu e falhou na nova regressão nos cinco jobs Windows, onde o servidor de teste retornou HTML sem stack trace. A regressão deixou de depender de `auto_prepend_file` e passou a usar um router temporário que chama explicitamente `public/index.php`. O ajuste não mudou o tratamento de produção.
- A [CI final](https://github.com/gouveatech/starter-kit-api-mcp/actions/runs/52614360588) aprovou 12/12 no SHA `8c7fe62e863df2d8c1667baf0a1500fdf4dda0b6`, incluindo os dez jobs PHP 8.1–8.5 em Ubuntu e Windows, a auditoria e o job de MySQL e Redis descartáveis.

**Parecer: correção HTTP homologada.** O aceite desta missão cobre a fronteira SAPI do Kit API/MCP. A homologação integral do Marco I3 continua separada.
