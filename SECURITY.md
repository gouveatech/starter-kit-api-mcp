# Política de Segurança — `gouveatech/starter-kit-api-mcp`

## Controles adotados na P1

- **Autenticação Bearer (fail-closed):** endpoints protegidos exigem header `Authorization: Bearer <token>` validado em tempo constante (`hash_equals`). Sem tokens configurados em `API_TOKENS`, nenhum token é aceito (`401`).
- **Autorização por escopos e isolamento de tenant:** cada token carrega `principal`, `tenantId` e lista de escopos. Falta de escopo retorna `403`.
- **Rate limiting:** aplicado às rotas da API via `gouveatech/rate-limiter`, retornando `429` em JSON quando excedido.
- **Cabeçalhos de segurança:** todas as respostas HTTP aplicam `SecurityHeaders` (`gouveatech/security`) e `Cache-Control: no-store`.
- **Tratamento seguro de erros:** respostas de erro são sempre JSON; com `APP_DEBUG=false`, mensagens internas e stack traces não são expostos.
- **MCP somente local (`stdio`):** ferramentas MCP não são expostas em rede HTTP na P1, operam em modo somente leitura (`readOnlyHint: true`) e nunca retornam `API_TOKENS` ou variáveis de ambiente sensíveis.
- **Ferramentas de dev isoladas:** `gouveatech/devtools-mcp` permanece apenas em `require-dev`.

## Como reportar vulnerabilidades

Utilize o canal privado da organização GouveaTech antes de divulgação pública, sem incluir tokens ou dados reais.
