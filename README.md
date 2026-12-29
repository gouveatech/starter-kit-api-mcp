# GouveaTech Starter Kit API/MCP (`gouveatech/starter-kit-api-mcp`)

Starter Kit oficial **API + MCP** da Onda 3 do ecossistema PHP GouveaTech, construído sobre `gouveatech/framework` (`^0.2.0`) e `gouveatech/mcp-server` (`^0.1.0`), sem duplicar núcleo JSON-RPC nem depender de Laravel ou React.

> **Status:** candidato à versão 0.1.0, ainda não publicado. A instalação por `create-project` abaixo passa a valer quando a versão estiver no Packagist.

## Requisitos

PHP 8.1 a 8.5 com `json`, `pdo` e `pdo_sqlite`, e Composer 2. O Node.js 18 ou superior é usado somente pelo `composer check`, na verificação do servidor MCP por um cliente externo.

## Instalação

```bash
composer create-project gouveatech/starter-kit-api-mcp minha-api
cd minha-api
php bin/api-admin setup
php bin/api-admin token:issue --principal=svc-demo --tenant=tenant-alpha --scopes=api:read,items:write
composer serve
```

Antes do `setup`, todas as rotas, inclusive `/health`, respondem `503`: o limite de requisições não funciona sem o seu armazenamento e recusa em vez de liberar.

O `create-project` instala as versões travadas e copia `.env.example` para `.env`, sem substituir um `.env` existente. Ele **não** cria banco, tabelas nem tokens: `setup` e `token:issue` são executados por você. O token aparece uma única vez.

```bash
curl -H "Authorization: Bearer <token>" http://localhost:8000/api/v1/me
```

O projeto criado é seu. Para produção: aponte o servidor web para `public/`, defina `APP_ENV=production`, mantenha `APP_DEBUG=false` e `display_errors` desligado, instale com `composer install --no-dev`, use HTTPS e dê escrita em `storage/` somente ao usuário do PHP. `composer serve` é apenas para desenvolvimento.

## Componentes reutilizados (Packagist)

- **Runtime (`require`):** `gouveatech/framework ^0.2.0`, `gouveatech/mcp-server ^0.1.0`, `gouveatech/rate-limiter ^0.2.1`, `gouveatech/authorization ^0.2.2`, `gouveatech/multitenant ^0.2.2`, `gouveatech/security ^0.2.0`, `gouveatech/validator ^0.2.1`, `nyholm/psr7 ^1.8.2`, `ext-pdo`, `ext-pdo_sqlite`, PSR-7 e PSR-15.
- **Sugeridos (`suggest`):** `ext-pdo_mysql` (backend MySQL) e `ext-redis` (backend opcional Redis).
- **Desenvolvimento (`require-dev`):** `gouveatech/devtools-mcp ^0.1.0`, `phpstan/phpstan ^2.1`, `phpunit/phpunit`.

## Endpoints HTTP JSON

| Método | Caminho | Autenticação | Escopo | Finalidade |
|---|---|---|---|---|
| `GET` | `/health` | Pública | — | Liveness check (`{"status":"ok"}`). |
| `GET` | `/api/v1/status` | Pública | — | Metadados públicos não sensíveis. |
| `GET` | `/api/v1/me` | Bearer Token | `api:read` | Identidade, tenant e escopos do cliente autenticado. |
| `POST` | `/api/v1/items/validate` | Bearer Token | `items:write` | Validação JSON com `gouveatech/validator` e fronteira de tenant. |

> Não existem endpoints HTTP públicos para emissão, rotação ou revogação de tokens.

## Rate Limiting persistente (`gouveatech/rate-limiter`)

- **SQLite (padrão):** `PdoRateLimitStore` com conexão PDO dedicada.
- **MySQL (opcional):** `PdoRateLimitStore` configurado via `API_RATE_LIMIT_MYSQL_*`.
- **File (opcional):** `FileRateLimitStore` via `API_RATE_LIMIT_FILE_DIR`.
- **Redis (opcional):** `RedisRateLimitStore` via `API_RATE_LIMIT_REDIS_*` (requer `ext-redis`).
- **PostgreSQL:** explicitamente recusado — o `PdoRateLimitStore` publicado suporta apenas SQLite e MySQL.
- **Memória:** `InMemoryRateLimitStore` é permitido somente em `APP_ENV=local` ou `testing`. O driver SQLite exige um arquivo persistente, inicializado pela CLI.
- **Indisponibilidade:** retorna HTTP `503` JSON (`rate_limit_unavailable`) em modo fail-closed.

## Tokens persistentes e CLI administrativa

O segredo de cada token é gerado via `random_bytes(32)` e exibido **uma única vez** na emissão/rotação. Apenas o hash `SHA-256` é gravado no banco.

### Inicialização de schema (separada do runtime HTTP)

```bash
php bin/api-admin setup
```

### Ciclo de vida de credenciais

```bash
# Emitir token (exibe plainTextToken uma única vez)
php bin/api-admin token:issue --principal=svc-demo --tenant=tenant-alpha --scopes=api:read,items:write --expires=2027-01-01T00:00:00Z

# Listar metadados (nunca expõe segredos ou hashes)
php bin/api-admin token:list --tenant=tenant-alpha

# Rotacionar (revoga o anterior e emite novo em transação)
php bin/api-admin token:rotate --id=tok_...

# Revogar
php bin/api-admin token:revoke --id=tok_...

# Limpar registros expirados de rate limit (prune)
php bin/api-admin rate-limit:prune --limit=1000
```

### Migração da configuração P1 (`API_TOKENS`)

1. Copie as novas variáveis de `.env.example` para `.env`.
2. Execute `php bin/api-admin setup`.
3. Para cada cliente de `API_TOKENS`, emita o token persistente via `php bin/api-admin token:issue`.
4. Durante a transição controlada em `local`/`testing` (ou com `API_ALLOW_ENV_TOKENS=true`), ambos os modos funcionam.
5. Ao concluir, remova `API_TOKENS` e mantenha `API_ALLOW_ENV_TOKENS=false` (padrão em `production`).

O formato `gtapi_` seguido de 64 caracteres hexadecimais em minúsculas é reservado aos tokens persistentes. Uma credencial desse formato só é validada pelo repositório persistente.

## Autorização e Multitenancy

- `BearerAuthMiddleware` nunca confia em `X-Tenant-Id`/`X-Tenant` como fonte de identidade: qualquer valor divergente do tenant do token retorna `403` (`tenant_mismatch`) via `TenantAccessGuard` (`gouveatech/multitenant`).
- Escopos e fronteira de tenant são avaliados por `ApiAuthorizationGuard` usando `AuthorizationManager` em `AuthorizationTenantMode::STRICT_MULTITENANT` (`gouveatech/authorization`).
- `ItemValidationController` também rejeita `tenantId`/`tenant_id` no JSON divergente do tenant autenticado.

## Servidor MCP local (`stdio`)

```bash
php bin/mcp-server
```

Ferramentas expostas (somente leitura, via `gouveatech/mcp-server`, nunca expostas em HTTP):
- `api_health`: estado seguro da API (sem tokens, senhas ou hashes).
- `api_list_endpoints`: catálogo declarativo de endpoints (`auth`: `all|public|bearer`).

## Qualidade e testes

```bash
composer install --no-interaction
composer validate --strict
php scripts/lint.php
php vendor/bin/phpunit
php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
composer audit --no-interaction
node scripts/mcp-client-check.mjs
```

Ou tudo em um comando: `composer check`.

## Segurança

Consulte [SECURITY.md](SECURITY.md).

## Licenciamento

- **Expressão Composer/SPDX:** `(MIT AND LicenseRef-GouveaTech-Source-Available-1.0)`
- **Texto integral:** [LICENSE](LICENSE) (`MIT License` + `Commons Clause 1.0` + `GouveaTech Commercial Integration and Attribution Addendum 1.0`)
- **Titular:** `Copyright (c) 2026 Angelo Gouvêa Alves da Silva`
- **Natureza:** source-available (não é licença Open Source aprovada pela OSI).
