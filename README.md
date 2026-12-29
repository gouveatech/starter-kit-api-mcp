# GouveaTech Starter Kit API/MCP (`gouveatech/starter-kit-api-mcp`)

Starter Kit oficial **API + MCP** da Onda 3 do ecossistema PHP GouveaTech, construído sobre `gouveatech/framework` (`^0.2.0`) e `gouveatech/mcp-server` (`^0.1.0`), sem duplicar núcleo JSON-RPC nem depender de Laravel ou React.

> **Status:** Fase **P1** concluída localmente (`GT-FRAMEWORK-112`). Sem tag, Release ou publicação no Packagist nesta fase.

## Componentes reutilizados (Packagist)

- **Runtime (`require`):** `gouveatech/framework ^0.2.0`, `gouveatech/mcp-server ^0.1.0`, `gouveatech/rate-limiter ^0.2.1`, `gouveatech/security ^0.2.0`, `gouveatech/validator ^0.2.1`, `nyholm/psr7 ^1.8.2`, PSR-7 e PSR-15.
- **Desenvolvimento (`require-dev`):** `gouveatech/devtools-mcp ^0.1.0`, `phpstan/phpstan ^2.1`, `phpunit/phpunit`.

## Endpoints HTTP JSON

| Método | Caminho | Autenticação | Escopo | Finalidade |
|---|---|---|---|---|
| `GET` | `/health` | Pública | — | Liveness check (`{"status":"ok"}`). |
| `GET` | `/api/v1/status` | Pública | — | Metadados públicos não sensíveis. |
| `GET` | `/api/v1/me` | Bearer Token | `api:read` | Identidade, tenant e escopos do cliente autenticado. |
| `POST` | `/api/v1/items/validate` | Bearer Token | `items:write` | Exemplo de validação JSON com `gouveatech/validator`. |

## Servidor MCP local (`stdio`)

Execução local:

```bash
php bin/mcp-server
```

Ferramentas expostas (somente leitura, via `gouveatech/mcp-server`):
- `api_health`: estado seguro da API (sem tokens nem segredos).
- `api_list_endpoints`: catálogo declarativo de endpoints (`auth`: `all|public|bearer`).

*Na P1, o servidor MCP opera apenas sobre `stdio` local e não é exposto em rede HTTP.*

## Configuração de ambiente

Copie `.env.example` para `.env` e configure `API_TOKENS` no formato:

```text
token|principal|tenantId|scope1,scope2;outro_token|...
```

Com `API_TOKENS` vazio, endpoints protegidos recusam acesso (`401` — fail-closed).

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
