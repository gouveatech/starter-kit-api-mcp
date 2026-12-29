# Política de Segurança — `gouveatech/starter-kit-api-mcp`

## Controles do Starter Kit

- **Autenticação Bearer:** endpoints protegidos validam o hash da credencial persistida com `hash_equals`. Tokens expirados ou revogados são recusados. O modo legado de ambiente respeita `API_ALLOW_ENV_TOKENS`, desabilitado por padrão em produção. Credenciais no formato gerado pelo repositório persistente pertencem exclusivamente a esse repositório.
- **Autorização por escopos e isolamento de tenant:** cada token carrega `principal`, `tenantId` e lista de escopos. Falta de escopo retorna `403`.
- **Rate limiting:** aplicado via `gouveatech/rate-limiter`, com `429` quando excedido e `503` JSON quando o backend estiver indisponível. Inicialize o schema via CLI antes de servir tráfego.
- **Cabeçalhos de segurança:** todas as respostas HTTP aplicam `SecurityHeaders` (`gouveatech/security`) e `Cache-Control: no-store`.
- **Tratamento seguro de erros:** respostas de erro são sempre JSON; com `APP_DEBUG=false`, mensagens internas e stack traces não são expostos.
- **MCP somente local (`stdio`):** as ferramentas operam em modo somente leitura e não são expostas nas rotas HTTP.
- **Ferramentas de dev isoladas:** `gouveatech/devtools-mcp` permanece apenas em `require-dev`.

Restrinja a CLI administrativa e os arquivos de configuração e de armazenamento do kit aos usuários de serviço e administradores autorizados. Configure o document root para `public/`, desative `APP_DEBUG` e a exibição de erros do PHP em produção e trate a saída de emissão e rotação como credencial.

## Como reportar vulnerabilidades

Use o relato privado de vulnerabilidades do GitHub ([Security → Report a vulnerability](https://github.com/gouveatech/starter-kit-api-mcp/security/advisories/new)) antes de divulgação pública, sem incluir tokens ou dados reais.

Versões com correção de segurança: a última `0.1.x`.
