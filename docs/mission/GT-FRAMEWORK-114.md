# GT-FRAMEWORK-114 — Revisão independente do Starter Kit API/MCP P2

## Retomada

- Base revisada: `56e63b2..7efeabf`. A CI original da P2 passou em 11/11.
- Candidato funcional `20f1939a2c67567cdc3786e2a0cdab790a5b6e30`: CI 12/12, incluindo MySQL e Redis descartáveis.
- O parecer cobre a P2 do Kit. Publicação e aceite integral do Marco I3 são etapas separadas.

## Escopo e evidência disponível

Fontes: sequência técnica da Onda 3, relatórios GT-FRAMEWORK-112 e GT-FRAMEWORK-113 no ADM, README, política de segurança, configuração, workflow e diff da P2. A revisão conferiu os contratos nas dependências instaladas pelo Composer: Framework `0.2.0`, MCP Server `0.1.0`, Rate Limiter `0.2.1`, Authorization e Multitenant `0.2.2`. A [CI original](https://github.com/gouveatech/starter-kit-api-mcp/actions/runs/52567028800) comprovou 11/11 jobs, com PHP 8.1–8.5 em Ubuntu e Windows. Ela usava resolução de dependências por runner, clone móvel do auditor e nenhum serviço MySQL ou Redis.

## Matriz da revisão

| Critério | Evidência e decisão |
|---|---|
| Rate limiting | A aplicação usa a conexão PDO dedicada e o store publicado para atomicidade por chave. A CLI cria o schema e executa a limpeza de SQLite ou File. Dois processos disputam a última vaga SQLite sem admitir duas requisições. Um bloqueio concorrente pode produzir 503 e a quota continua fail-closed. PostgreSQL é recusado pelo contrato atual. |
| Falha de backend | Regressão com caminho SQLite de fixture não inicializável. Antes, a exceção ocorria no bootstrap, fora do tratamento HTTP. A conexão agora é aberta dentro do middleware e a resposta contém 503, sem caminho interno e com cache desabilitado. O SQLite de runtime exige o arquivo inicializado e recusa memória e URI. Redis confirma autenticação e seleção de banco. |
| Tokens | Emissão usa `random_bytes(32)`; a persistência guarda o hash e a consulta confirma a comparação com `hash_equals`. A suíte confirma expiração, revogação, ausência de rotas administrativas e aprovação do token substituto. Uma falha forçada de inserção mantém o original ativo e deixa um só registro. A rotação recusa transações abertas pelo chamador. |
| Compatibilidade de tokens de ambiente | O modo legado respeita a desativação explícita e permanece desabilitado por padrão em produção. Uma credencial no formato reservado ao repositório persistente não é validada pelo legado após a revogação. |
| Autorização e isolamento | O token fornece principal, tenant e escopos. `AuthorizationManager` em modo multitenant estrito e `TenantAccessGuard` avaliam o acesso. Os testes confirmam 401 para credencial inválida, 403 para escopo ausente ou tenant divergente e vínculo do resultado ao tenant autenticado. Os cabeçalhos e os dois campos do corpo são comparados, sem substituir a identidade. |
| HTTP e MCP | A API preserva respostas JSON. O MCP usa o servidor publicado e mantém `api_health` e `api_list_endpoints` somente leitura em stdio. O cliente externo Node executou sessões de protocolo e o teste de processo verificou ausência de token nas saídas. Não há transporte MCP nas rotas HTTP. |
| Dependências e CI | O lock local da P2 foi incorporado após validação estrita e instalação limpa: 49 dists HTTPS, sem repository local. A CI verifica o lock e usa a action aprovada em `5fd530c67ee46c16ed6e120c035c1bba04370e11`, com limiar low para código e high para Git. A política Git usa a identidade oficial e mantém a execução de metadados nos pushes. |

## Achados corrigidos

- **Alta, disponibilidade e resposta segura:** o bootstrap antecipava o I/O dos backends. A criação do limitador e a conexão de tokens agora ficam nos limites de erro dos middlewares. O rate limit rejeita configuração SQLite não persistente e confirma a seleção do Redis.
- **Alta, consistência do ciclo de vida:** a rotação reutilizava transações de terceiros, deixando a revogação pendente em caso de falha. A operação exige transação própria e faz rollback da revogação e da emissão em conjunto.
- **Média, coerência da autenticação:** a escolha do driver legado sobrepunha a desativação do fallback. O flag é respeitado e o formato das credenciais persistentes fica restrito ao repositório correspondente.
- **Média, diagnósticos e reprodução:** erros operacionais da CLI retornam mensagem genérica. O lock e a referência imutável de auditoria passam a integrar o controle versionado.

## Validações locais e limites

PHP 8.5.13: PHPUnit com 19 testes e 178 asserções, PHPStan máximo, lint de 45 arquivos, cliente Node externo, Composer validate strict, Composer audit do lock sem avisos e Code Audit. No candidato original, as regressões da conexão SQLite, configuração SQLite efêmera e transação ambiente falharam antes da correção.

A [CI final 52570571669](https://github.com/gouveatech/starter-kit-api-mcp/actions/runs/52570571669) aprovou 12/12 jobs no SHA funcional `20f1939a2c67567cdc3786e2a0cdab790a5b6e30`. A matriz cobre PHP 8.1–8.5 em Windows e Ubuntu. O job Linux de serviços descartáveis passou com MySQL 8.4 para tokens e rate limit, e Redis 7.4 para rate limit. O teste confirmou persistência entre instâncias, revogação e substituição observadas pelo HTTP e retorno 503 em configuração inválida de banco Redis. PHPStan máximo, auditoria do lock e a composite action também passaram no workflow.

File usa armazenamento local e não foi homologado em sistema de arquivos compartilhado. Redis requer uma política operacional que preserve as chaves até o vencimento. A prova de CI usa serviços locais descartáveis e não certifica transporte, permissões ou topologia de produção. A CLI de auditoria aceita trailers com a identidade principal mesmo com as listas adicionais vazias. As rotinas de produção precisam manter o document root em `public/` e restringir o acesso à CLI e ao armazenamento.

**Parecer independente: P2 aprovada para a próxima etapa.** O Kit permanece privado. Este aceite não é homologação pública do pacote nem aprovação integral do Marco I3.
