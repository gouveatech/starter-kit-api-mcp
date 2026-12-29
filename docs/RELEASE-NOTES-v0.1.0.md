# GouveaTech Starter Kit API/MCP v0.1.0

Primeira versão pública de um projeto pronto para começar uma API PHP com acesso por agentes (MCP).

- API JSON com tokens Bearer guardados como hash, emissão, rotação e revogação por linha de comando.
- Escopos e isolamento por tenant em cada requisição autenticada.
- Limite de requisições persistente (SQLite, MySQL, arquivo ou Redis), que recusa com 503 quando indisponível.
- Servidor MCP local por `stdio`, somente leitura, com `api_health` e `api_list_endpoints`.
- PHP 8.1 a 8.5.

```bash
composer create-project gouveatech/starter-kit-api-mcp minha-api
```

Licença source-available: MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution
Addendum 1.0. Não é uma licença open source aprovada pela OSI. Vale o texto do arquivo `LICENSE`.
