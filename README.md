# plugin-MDC

Plugin da Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares para o Mapas Culturais. Reúne as funcionalidades do programa; os aspectos visuais ficam no tema `MestresDaCultura`.

## Namespace

O diretório e o namespace são `MDC`, e não `MestresDaCultura`.

O autoloader do projeto mantém um mapa plano de namespace para diretório, no qual os temas são registrados antes dos plugins. Se os dois usassem o mesmo nome, o diretório do plugin nunca seria registrado e o plugin seria ignorado sem erro, sem aviso e sem log.

Pelo mesmo mecanismo, a resolução substitui todas as ocorrências do namespace no nome da classe — então nenhuma classe, subpasta ou sub-namespace daqui pode conter `MDC` no nome, sob pena de gerar um caminho corrompido.

## Habilitar

Adicione `MDC` à lista `plugins` da configuração e defina no ambiente `MDC_OPPORTUNITY_ID`, o id da oportunidade das mestras, `MDC_FESTIVITY_OPPORTUNITY_ID`, o da oportunidade dos festejos (ver abaixo), `MDC_SEAL_ID`, o id do selo "Mestra e Mestre das Culturas Tradicionais e Populares", e `MDC_FESTIVITY_SEAL_ID`, o do selo dos festejos, que o gestor cria com o texto do certificado (sem padrão: os ids mudam por ambiente). As chaves são lidas pelo plugin, e não pelo tema, porque os db-updates rodam pela linha de comando como site principal. Os jobs do programa rodam no subsite dos Mestres (o primeiro subsite ativo com o tema dos Mestres); sem ele, os db-updates que os agendam ficam pendentes. A oportunidade do programa precisa estar no subsite dos Mestres: é o subsite dela que diz para onde vão as páginas do programa abertas em outro site.

Na configuração do subsite dos Mestres, ligue "Filtrar oportunidades do subsite", "Filtrar projetos do subsite" e "Filtrar eventos do subsite" (`filter_subsite_opportunity`, `filter_subsite_project` e `filter_subsite_event`): sem isso, o saasSuperAdmin vê no subsite as oportunidades, os projetos e os eventos dos outros subsites. Agentes ficam sem filtro: mestres e moderadores podem ter se cadastrado por outro subsite.

## Oportunidade das mestras

Criada do zero em cada ambiente, pela importação do arquivo `data/mestres-oportunidade.json`, que traz o formulário e a marca do programa (a fase de moderação com autoaplicação, os campos que a comissão vê, o fluxo contínuo e o resultado publicado vêm dela):

1. Entrar como saasSuperAdmin no subsite dos Mestres e importar o arquivo em "Importar oportunidade", como "Rascunho", com "Limites de vagas" marcado (traz o limite de uma inscrição por pessoa) e vinculada ao projeto do programa.
2. Pôr o id criado em `MDC_OPPORTUNITY_ID` e reiniciar a aplicação.
3. Montar a comissão de moderação na fase "Moderação do cadastro", à mão: as pessoas mudam por ambiente.
4. Publicar a oportunidade.

## Oportunidade dos festejos

Criada do zero em cada ambiente, pela importação do arquivo `data/festejos-oportunidade.json`, que traz a marca do programa (a fase de moderação com autoaplicação, os campos que a comissão vê, o fluxo contínuo e o resultado publicado vêm dela):

1. Entrar como saasSuperAdmin no subsite dos Mestres e importar o arquivo em "Importar oportunidade", como "Rascunho", com "Limites de vagas" desmarcado e vinculada ao mesmo projeto da oportunidade das mestras.
2. Pôr o id criado em `MDC_FESTIVITY_OPPORTUNITY_ID` e reiniciar a aplicação. Até lá, a oportunidade não tem as travas do programa.
3. Montar a comissão de moderação na fase "Moderação do festejo", à mão: as pessoas mudam por ambiente.
4. Publicar a oportunidade: em rascunho, ela não recebe inscrições.

A oportunidade dos festejos precisa ficar no mesmo subsite da das mestras; fora dele, ou como fase de outra oportunidade, o plugin a ignora e registra um aviso no log.

## Componentes

Os componentes Vue ficam em `components/` e o visual deles fica no tema `MestresDaCultura`. A exceção é a ficha da inscrição, uma tela do BaseV1 onde o CSS do tema não chega: o estilo dela fica aqui, em `assets-src/sass/` (compilado com `pnpm run build` em `assets/css/plugin-MDC.css`).

As bibliotecas de que um componente precisa vão em `dependencies` no `package.json` e são expostas como global por um arquivo de `assets-src/js`, como no módulo Components do core: a curadoria usa partes do d3 e os ajudantes de texto da árvore (`assets-src/js/tree-curation.js`, globais `TreeMapD3` e `MdcTreeText`), carregados só na página da curadoria. O compilado (`assets/` e `mix-manifest.json`) não é versionado: a imagem o gera com `pnpm run build` (`docker/Dockerfile`), e no dev o container compila ao subir.

A pasta `assets/` precisa existir mesmo que fique vazia: o core acha o `script.js` de um componente como `assets/../components/<nome>/script.js`, e sem ela as páginas que usam o componente quebram com `Asset not found`.

## Curadoria das árvores

Página `painel/mdc-tree-curation`, só para administradores do subsite do programa. A mesma tela cura as três árvores,
escolhidas em `tree` (`atuacao`, `festejos-classificacao`, `festejos-economia`); o que muda entre elas (textos, níveis,
uso, arquivo da carga e se há a fila "Não encontrou?") está em `Services/CurationTrees`. A fila e as rotas dela recebem
a árvore em `tree`; as decisões da fila ficam por árvore.

- **Regras** em serviços: `TreeCuration` (adicionar, renomear, reordenar, mover, desativar, reativar), `TreeEquivalence` (equivalências) e `OtherQueue` (fila "Não encontrou?"). Regra quebrada lança `Exceptions\CurationRefused`, com a mensagem que a tela mostra.
- **Rotas** no controller `mdc`, com `tree` nas leituras e no adicionar na raiz: `GET curationTree`, `curationOthers` e `curationExport`; `POST curationAdd`, `curationRename`, `curationReorder`, `curationMove`, `curationDisable`, `curationEnable`, `curationEquivalence`, `curationEquivalenceUndo`, `curationOtherCreate`, `curationOtherAssociate` e `curationOtherArchive`.
- **Tela:** `mdc-tree-curation` (página e abas), `mdc-tree-map`, `mdc-tree-search`, `mdc-tree-node-panel` e `mdc-tree-others`; visual no tema.
- **Tabelas:** `mdc_tree_node` (itens, com revisões do core), `mdc_tree_equivalence` e `mdc_tree_other_review`, todas criadas por db-update. Nenhuma ação da curadoria altera as respostas dos cadastros.
- **Implantação:** os db-updates criam as tabelas; quando a entidade `Node` ganha método, as classes de proxy do Doctrine precisam ser geradas de novo (`scripts/generate-proxies.sh`).

## Paliativos

- **Fotos e vídeos do agente na ficha do v1** (`Services/AgentMediaView.php`): o `registration-field-view.php` do core não trata os campos `@gallery` e `@videos` e os mostra como `[object Object]`. Na oportunidade do programa, o plugin entrega esses campos já montados em HTML, e a foto clicada abre no `<mdc-photo-viewer>`, na página de cima (`assets-src/js/plugin-MDC.js`). Retirar quando o core os exibir.
- **Planilha de inscrições** (`Services/RegistrationsSpreadsheet.php`): o job de exportação junta valores em lista com vírgula e apaga quebras de linha. A atuação sai como caminhos separados por " | ". Na oportunidade do programa: fotos, vídeos e links saem como "nome: endereço" e caixas de marcar como "Sim"/"Não"; a consulta sempre pede o status (sem ele, os campos do agente saem do perfil atual, e não do que foi enviado) e os dados dos agentes (sem eles, o responsável sai em branco); e as colunas que nunca têm resposta (seções do formulário e nome do projeto) saem do arquivo.
