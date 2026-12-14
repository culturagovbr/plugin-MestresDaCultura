<?php

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;
use MDC\Entities\Node;
use MDC\Jobs\RefreshTreeCopies;
use MDC\Jobs\ReleaseStaleDrafts;
use MDC\Plugin;
use MDC\Services;

use function MapasCulturais\__column_exists;
use function MapasCulturais\__exec;
use function MapasCulturais\__table_exists;

// Chaves prefixadas: o core acumula os arquivos com `+=`, e chave repetida some sem erro.
return [
    'mdc: cria a tabela da árvore de atuação' => function () {
        if (__table_exists('mdc_tree_node')) {
            return;
        }

        __exec('
            CREATE TABLE mdc_tree_node (
                id SERIAL NOT NULL,
                parent_id INT DEFAULT NULL,
                name VARCHAR(255) NOT NULL,
                level SMALLINT NOT NULL,
                display_order INT NOT NULL,
                status SMALLINT NOT NULL,

                PRIMARY KEY(id)
            )');

        __exec('
            ALTER TABLE mdc_tree_node
                ADD CONSTRAINT FK_mdc_tree_node_parent
                FOREIGN KEY (parent_id) REFERENCES mdc_tree_node(id) ON DELETE CASCADE');

        __exec('CREATE INDEX IDX_mdc_tree_node_parent_order ON mdc_tree_node (parent_id, display_order)');

        // O índice de irmãos não alcança a raiz: no Postgres nulo não é igual a nulo.
        __exec('CREATE UNIQUE INDEX UNQ_mdc_tree_node_sibling ON mdc_tree_node (parent_id, name) WHERE status > 0');
        __exec('CREATE UNIQUE INDEX UNQ_mdc_tree_node_root ON mdc_tree_node (name) WHERE parent_id IS NULL AND status > 0');
    },

    // Separa as árvores na mesma tabela: a de atuação e as listas do festejo.
    'mdc: separa as árvores na tabela da árvore de atuação' => function () {
        if (__column_exists('mdc_tree_node', 'tree')) {
            return;
        }

        __exec("ALTER TABLE mdc_tree_node ADD tree VARCHAR(40) DEFAULT 'atuacao' NOT NULL");
    },

    // O nome do segmento é único dentro de cada árvore.
    'mdc: nome do segmento único por árvore' => function () {
        __exec('DROP INDEX IF EXISTS UNQ_mdc_tree_node_root');
        __exec('CREATE UNIQUE INDEX UNQ_mdc_tree_node_root ON mdc_tree_node (tree, name) WHERE parent_id IS NULL AND status > 0');
    },

    'mdc: registra o nó da árvore no enum object_type' => function () {
        __exec('
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_enum
                    WHERE enumlabel = \'MDC\Entities\Node\'
                      AND enumtypid = (SELECT oid FROM pg_type WHERE typname = \'object_type\')
                ) THEN
                    ALTER TYPE object_type ADD VALUE \'MDC\Entities\Node\';
                END IF;
            END $$;
        ');
    },

    // Cria cada item pela entidade, com o nível e a revisão de criação.
    'mdc: carrega a árvore de atuação' => function () {
        $conn = App::i()->em->getConnection();

        // Só carrega com a tabela vazia.
        if ($conn->fetchOne('SELECT 1 FROM mdc_tree_node WHERE tree = ? LIMIT 1', [Node::TREE_ACTING])) {
            return;
        }

        $tree = json_decode(file_get_contents(__DIR__ . '/data/atuacao.json'), true, flags: JSON_THROW_ON_ERROR);

        $create = function (array $items, ?Node $parent) use (&$create) {
            foreach ($items as $position => $item) {
                $node = new Node;
                $node->parent = $parent;
                $node->name = $item['name'];
                $node->displayOrder = $position + 1;
                $node->save(true);

                $create($item['children'] ?? [], $node);
            }
        };

        // Carrega a árvore inteira numa transação.
        $conn->beginTransaction();

        try {
            $create($tree, null);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    },

    // "Item equivale a referência": vale para os relatórios, nunca altera as respostas.
    'mdc: cria a tabela de equivalências da árvore' => function () {
        if (__table_exists('mdc_tree_equivalence')) {
            return;
        }

        __exec('
            CREATE TABLE mdc_tree_equivalence (
                node_id INT NOT NULL,
                equivalent_to INT NOT NULL,
                user_id INT DEFAULT NULL,
                create_timestamp TIMESTAMP NOT NULL DEFAULT NOW(),

                PRIMARY KEY(node_id),
                CONSTRAINT CHK_mdc_tree_equivalence_self CHECK (node_id <> equivalent_to)
            )');

        __exec('
            ALTER TABLE mdc_tree_equivalence
                ADD CONSTRAINT FK_mdc_tree_equivalence_node
                FOREIGN KEY (node_id) REFERENCES mdc_tree_node(id) ON DELETE CASCADE');

        __exec('
            ALTER TABLE mdc_tree_equivalence
                ADD CONSTRAINT FK_mdc_tree_equivalence_target
                FOREIGN KEY (equivalent_to) REFERENCES mdc_tree_node(id) ON DELETE CASCADE');

        __exec('
            ALTER TABLE mdc_tree_equivalence
                ADD CONSTRAINT FK_mdc_tree_equivalence_user
                FOREIGN KEY (user_id) REFERENCES usr(id) ON DELETE SET NULL');

        __exec('CREATE INDEX IDX_mdc_tree_equivalence_target ON mdc_tree_equivalence (equivalent_to)');
    },

    // Decisões da fila "Não encontrou?": o que a curadoria fez com cada texto de "Outro", agrupado pelo
    // lugar onde foi escrito. As respostas não mudam.
    'mdc: cria a tabela de decisões da fila "Não encontrou?"' => function () {
        if (__table_exists('mdc_tree_other_review')) {
            return;
        }

        __exec("
            CREATE TABLE mdc_tree_other_review (
                id SERIAL NOT NULL,
                parent_id INT DEFAULT NULL,
                text_key VARCHAR(255) NOT NULL,
                decision VARCHAR(16) NOT NULL,
                node_id INT DEFAULT NULL,
                note TEXT DEFAULT NULL,
                user_id INT DEFAULT NULL,
                create_timestamp TIMESTAMP NOT NULL DEFAULT NOW(),

                PRIMARY KEY(id),
                CONSTRAINT CHK_mdc_tree_other_review_decision CHECK (decision IN ('created', 'associated', 'archived'))
            )");

        __exec('
            ALTER TABLE mdc_tree_other_review
                ADD CONSTRAINT FK_mdc_tree_other_review_parent
                FOREIGN KEY (parent_id) REFERENCES mdc_tree_node(id) ON DELETE CASCADE');

        __exec('
            ALTER TABLE mdc_tree_other_review
                ADD CONSTRAINT FK_mdc_tree_other_review_node
                FOREIGN KEY (node_id) REFERENCES mdc_tree_node(id) ON DELETE SET NULL');

        __exec('
            ALTER TABLE mdc_tree_other_review
                ADD CONSTRAINT FK_mdc_tree_other_review_user
                FOREIGN KEY (user_id) REFERENCES usr(id) ON DELETE SET NULL');

        // Uma decisão por texto em cada lugar; o "geral" (sem pai) entra como 0.
        __exec('CREATE UNIQUE INDEX UNQ_mdc_tree_other_review ON mdc_tree_other_review (COALESCE(parent_id, 0), text_key)');
    },

    // Nomes que se repetem de propósito na árvore, que a curadoria não vê apontados como duplicata. Chave sem acento,
    // espaço nem pontuação (TreeDuplicates::key).
    'mdc: cria a tabela de repetições legítimas da árvore' => function () {
        if (__table_exists('mdc_tree_legit_repeat')) {
            return;
        }

        __exec('
            CREATE TABLE mdc_tree_legit_repeat (
                name_key VARCHAR(255) NOT NULL,
                user_id INT DEFAULT NULL,
                create_timestamp TIMESTAMP NOT NULL DEFAULT NOW(),

                PRIMARY KEY(name_key)
            )');

        __exec('
            ALTER TABLE mdc_tree_legit_repeat
                ADD CONSTRAINT FK_mdc_tree_legit_repeat_user
                FOREIGN KEY (user_id) REFERENCES usr(id) ON DELETE SET NULL');

        // Materiais e funções que valem em vários lugares, o instrumento que se faz (Luthieria) e o que se toca
        // (Música), e pares de nomes parecidos que são manifestações diferentes.
        $keys = ['madeira', 'ferro', 'ceramica', 'fibrasnaturais', 'terreiro', 'rabeca', 'tambores', 'viola', 'violas',
            'pifano', 'pifanos', 'xilogravura', 'violeiro', 'bloco', 'cortejo', 'pintura', 'guerreiro', 'sambadeira',
            'mineiropau', 'maneiropau', 'cavalgada', 'cavalhada'];

        foreach ($keys as $key) {
            __exec("INSERT INTO mdc_tree_legit_repeat (name_key) VALUES ('{$key}')");
        }
    },

    // Sem o subsite dos Mestres, fica pendente.
    'mdc: agenda a devolução diária dos rascunhos de moderação parados' => function () {
        return ReleaseStaleDrafts::schedule();
    },

    // Publica os dados dos mestres já aprovados, como numa aprovação nova; sem a oportunidade do programa, fica pendente.
    'mdc: publica os dados dos mestres já aprovados' => function () {
        $app = App::i();
        $opportunity = (new Services\FixedOpportunity)->get();

        if (!$opportunity) {
            return false;
        }

        $registrations = $app->repo('Registration')->findBy(['opportunity' => $opportunity, 'status' => Registration::STATUS_APPROVED]);
        foreach ($registrations as $registration) {
            (new Services\MasterPublicData)->publish($registration);
        }
    },

    // A pergunta "Identifique o festejo no calendário" passa a escolher um festejo publicado; sem a oportunidade do
    // programa, fica pendente.
    'mdc: o festejo do cadastro dos Mestres passa a ser escolhido no Calendário' => function () {
        if (!(new Services\FixedOpportunity)->get()) {
            return false;
        }

        Services\FestivityField::convertTheMastersQuestion();
    },

    // Segmentos com as tipologias e segmentos com as atividades da economia criativa, pela entidade.
    'mdc: carrega as árvores dos festejos' => function () {
        $conn = App::i()->em->getConnection();
        $trees = [
            Node::TREE_FESTIVITY_CLASSIFICATION => ['festejos-classificacao', 'tipologias'],
            Node::TREE_FESTIVITY_ECONOMY => ['festejos-economia', 'ocupacoes'],
        ];

        foreach ($trees as $tree => [$file, $children]) {
            // Só carrega a árvore vazia.
            if ($conn->fetchOne('SELECT 1 FROM mdc_tree_node WHERE tree = ? LIMIT 1', [$tree])) {
                continue;
            }

            $items = json_decode(file_get_contents(__DIR__ . "/data/{$file}.json"), true, flags: JSON_THROW_ON_ERROR)['itens'];
            $conn->beginTransaction();

            try {
                foreach ($items as $position => $item) {
                    $segment = new Node;
                    $segment->tree = $tree;
                    $segment->name = $item['segmento'];
                    $segment->displayOrder = $position + 1;
                    $segment->save(true);

                    foreach ($item[$children] as $order => $name) {
                        $node = new Node;
                        $node->parent = $segment;
                        $node->name = $name;
                        $node->displayOrder = $order + 1;
                        $node->save(true);

                        // As subtipologias da tipologia, quando o arquivo traz.
                        foreach ($item['subtipologias'][$name] ?? [] as $position_below => $name_below) {
                            $below = new Node;
                            $below->parent = $node;
                            $below->name = $name_below;
                            $below->displayOrder = $position_below + 1;
                            $below->save(true);
                        }
                    }
                }

                $conn->commit();
            } catch (\Throwable $e) {
                $conn->rollBack();
                throw $e;
            }
        }
    },

    // A repetição legítima vale na árvore em que foi marcada.
    'mdc: separa por árvore as repetições legítimas' => function () {
        if (__column_exists('mdc_tree_legit_repeat', 'tree')) {
            return;
        }

        __exec("ALTER TABLE mdc_tree_legit_repeat
            ADD COLUMN tree VARCHAR(40) NOT NULL DEFAULT 'atuacao',
            DROP CONSTRAINT mdc_tree_legit_repeat_pkey,
            ADD PRIMARY KEY (tree, name_key)");
    },

    // A decisão da fila "Não encontrou?" vale na árvore em que foi tomada.
    'mdc: separa por árvore as decisões da fila do Não encontrou' => function () {
        __exec("ALTER TABLE mdc_tree_other_review ADD COLUMN IF NOT EXISTS tree VARCHAR(40) NOT NULL DEFAULT 'atuacao'");
        __exec('CREATE UNIQUE INDEX IF NOT EXISTS UNQ_mdc_tree_other_review_tree ON mdc_tree_other_review (tree, COALESCE(parent_id, 0), text_key)');

        // O índice antigo só sai com o novo no lugar.
        if (App::i()->em->getConnection()->fetchOne("SELECT 1 FROM pg_indexes WHERE indexname = 'unq_mdc_tree_other_review_tree'")) {
            __exec('DROP INDEX IF EXISTS UNQ_mdc_tree_other_review');
        }
    },

    // Os festejos aprovados e no ar ganham a situação "publicada"; sem a oportunidade dos festejos, fica pendente.
    'mdc: marca a publicação dos festejos já aprovados' => function () {
        return Services\FestivityPublication::markExistingPublications() !== null;
    },

    // As perguntas do portfólio passam a ser achadas pela marca; sem a oportunidade do programa, fica pendente.
    'mdc: marca as perguntas do portfólio' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        foreach (Services\MasterPortfolio::markTheQuestions($opportunity) as $missing) {
            App::i()->log->warning("mdc: pergunta do portfólio não achada pelo título: {$missing}");
        }
    },

    // O e-mail e o telefone privados antes do aceite do público; sem a oportunidade do programa, fica pendente.
    'mdc: põe o contato privado antes do aceite do público' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $mark = Services\MasterPortfolio::MARK;

        // Por contato, o aceite do público (marcado), o campo público e o privado do agente; só troca a ordem entre eles.
        foreach (['emailPublico' => 'emailPrivado', 'telefonePublico' => 'telefone1'] as $key => $privateKey) {
            $fields = $opportunity->registrationFieldConfigurations;
            usort($fields, fn ($a, $b) => [$a->step?->displayOrder, $a->displayOrder, $a->id] <=> [$b->step?->displayOrder, $b->displayOrder, $b->id]);
            $find = fn (string $type, string $entry, string $value) => current(array_filter($fields, fn ($field) => $field->fieldType === $type && (((array) $field->config)[$entry] ?? null) === $value)) ?: null;
            [$consent, $public, $private] = [$find('checkbox', $mark, $key), $find('agent-owner-field', 'entityField', $key), $find('agent-owner-field', 'entityField', $privateKey)];

            if (!$consent || !$private || $consent->step?->id !== $private->step?->id) {
                App::i()->log->warning("mdc: contato não reordenado: {$key}");
                continue;
            }

            if ($private->displayOrder < $consent->displayOrder) {
                continue;
            }

            $moved = array_filter([$private, $consent, $public]);
            $orders = array_map(fn ($field) => $field->displayOrder, $moved);
            sort($orders);

            // Só move um bloco seguido, sem outro campo ou anexo da etapa no meio.
            $between = array_filter(
                [...$opportunity->registrationFieldConfigurations, ...$opportunity->registrationFileConfigurations],
                fn ($item) => $item->step?->id === $consent->step?->id && !in_array($item, $moved, true)
                    && $item->displayOrder >= $orders[0] && $item->displayOrder <= end($orders)
            );

            if ($between || $public?->step?->id !== $consent->step?->id || count(array_unique($orders)) !== count($orders)) {
                App::i()->log->warning("mdc: contato não reordenado: {$key}");
                continue;
            }

            foreach (array_values($moved) as $position => $field) {
                $field->displayOrder = $orders[$position];
                App::i()->conn->executeStatement(
                    'UPDATE registration_field_configuration SET display_order = :order WHERE id = :id',
                    ['id' => $field->id, 'order' => $orders[$position]]
                );
            }
        }
    },

    // A seção de endereço passa a "Onde você vive"; sem a oportunidade do programa, fica pendente.
    'mdc: renomeia a seção de endereço para Onde você vive' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        // chave => [tipo, título antigo, título novo]; a pergunta que já tem outro título fica como está.
        $renames = [
            'secao' => ['section', 'Endereço', 'Onde você vive'],
            'pais' => ['select', 'Qual País você vive?', 'País'],
            'municipio' => ['municipio', 'Qual Cidade você vive?', 'Estado e cidade'],
            'territorio' => ['select', 'Qual Território você vive?', 'Território'],
        ];

        foreach ($renames as $key => [$type, $old, $new]) {
            $fields = array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === $type);
            $titles = array_map(fn ($field) => trim((string) $field->title), $fields);
            $found = array_keys($titles, $old, true);

            if (count($found) !== 1) {
                if (!in_array($new, $titles, true)) {
                    App::i()->log->warning("mdc: pergunta de endereço não renomeada: {$key}");
                }
                continue;
            }

            App::i()->conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id = :id', ['id' => $fields[$found[0]]->id, 'title' => $new]);
        }
    },

    // A região antes de Estado e cidade, preenchida pela UF nos cadastros que já têm cidade; sem a oportunidade do
    // programa, fica pendente.
    'mdc: cria a pergunta da região no formulário das mestras' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $mark = Services\AddressRegion::MARK;
        $city = Services\MasterAddress::cityIdOf($opportunity);
        $region = null;

        foreach ($conn->fetchAllKeyValue('SELECT id, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id', ['id' => $opportunity->id]) as $id => $config) {
            $config = json_decode((string) $config, true);
            $region ??= is_array($config) && ($config[$mark] ?? null) === Services\AddressRegion::REGION ? (int) $id : null;
        }

        if (!$city) {
            App::i()->log->warning('mdc: pergunta da região não criada: o formulário não tem a de município');
            return;
        }

        // A região toma o lugar da cidade, que desce uma posição com o que vem depois na etapa.
        if (!$region) {
            $row = $conn->fetchAssociative('SELECT step_id, display_order FROM registration_field_configuration WHERE id = :id', ['id' => $city]);
            $where = 'opportunity_id = :opportunity AND step_id = :step AND display_order >= :order';
            $params = ['opportunity' => $opportunity->id, 'step' => $row['step_id'], 'order' => $row['display_order']];
            $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
            $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE {$where}", $params);

            $region = (int) $conn->fetchOne("SELECT nextval('registration_field_configuration_id_seq')");
            $conn->executeStatement(
                "INSERT INTO registration_field_configuration
                    (id, opportunity_id, title, description, categories, required, field_type, field_options, max_size, display_order,
                     config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id)
                 SELECT :id, opportunity_id, :title, '', categories, TRUE, 'select', :options, max_size, :order,
                     :config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id
                 FROM registration_field_configuration WHERE id = :city",
                [
                    'id' => $region,
                    'city' => $city,
                    'title' => i::__('Região'),
                    'options' => json_encode(Services\AddressRegion::REGIONS),
                    'order' => $row['display_order'],
                    'config' => json_encode([$mark => Services\AddressRegion::REGION]),
                ]
            );
        }

        // A região pela UF dos cadastros que têm cidade e ainda não têm região.
        $rows = $conn->fetchAllKeyValue(
            'SELECT r.id, m.value FROM registration r
                JOIN registration_meta m ON m.object_id = r.id AND m.key = :city
                WHERE r.opportunity_id = :opportunity
                AND NOT EXISTS (SELECT 1 FROM registration_meta x WHERE x.object_id = r.id AND x.key = :region)',
            ['opportunity' => $opportunity->id, 'city' => "field_{$city}", 'region' => "field_{$region}"]
        );
        $filled = 0;

        foreach ($rows as $registration => $value) {
            $decoded = json_decode((string) $value, true);
            $name = Services\AddressRegion::of(Services\AddressRegion::ufOf(is_string($decoded) ? $decoded : (string) $value));

            if ($name === '') {
                continue;
            }

            $conn->insert('registration_meta', [
                'id' => $conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                'object_id' => $registration,
                'key' => "field_{$region}",
                'value' => $name,
            ]);
            $filled++;
        }

        App::i()->log->info("mdc: região preenchida em {$filled} cadastros");
    },

    // As perguntas dos marcadores sociais obrigatórias; sem a oportunidade do programa, fica pendente.
    'mdc: torna obrigatórias as perguntas dos marcadores sociais' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $byEntityField = [];

        foreach ($conn->fetchAllAssociative(
            'SELECT id, field_type, config, conditional, conditional_field FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        ) as $row) {
            $config = json_decode((string) $row['config'], true);

            if ($row['field_type'] === 'agent-owner-field' && is_array($config) && isset($config['entityField'])) {
                $byEntityField[$config['entityField']] ??= $row;
            }
        }

        $ids = [];
        $missing = [];

        // Pergunta que grava o campo do agente.
        foreach (['genero', 'orientacaoSexual', 'raca'] as $key) {
            isset($byEntityField[$key]) ? $ids[] = (int) $byEntityField[$key]['id'] : $missing[] = $key;
        }

        // A pergunta da deficiência e a da comunidade ou, quando dependem de um Sim ou Não, a desse Sim ou Não.
        foreach (['pessoaDeficiente', 'comunidadesTradicional'] as $key) {
            $row = $byEntityField[$key] ?? null;

            if ($row && !$row['conditional']) {
                $ids[] = (int) $row['id'];
            } elseif ($row && preg_match('/^field_(\d+)$/', (string) $row['conditional_field'], $match)) {
                $ids[] = (int) $match[1];
            } else {
                $missing[] = $key;
            }
        }

        if ($ids) {
            $conn->executeStatement(
                'UPDATE registration_field_configuration SET required = TRUE WHERE opportunity_id = :opportunity AND id IN (:ids) AND required = FALSE',
                ['opportunity' => $opportunity->id, 'ids' => $ids],
                ['ids' => ArrayParameterType::INTEGER]
            );
        }

        foreach ($missing as $key) {
            App::i()->log->warning("mdc: pergunta de marcador social não achada: {$key}");
        }
    },

    // No notório saber, instituição e data no lugar da descrição; os comprovantes com títulos próprios. Sem a
    // oportunidade do programa, fica pendente.
    'mdc: pede instituição e data do notório saber e dá título aos comprovantes' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $mark = Services\MasterPortfolio::MARK;
        $rows = $conn->fetchAllAssociativeIndexed(
            'SELECT id, field_type, title, config, conditional_field, display_order, step_id FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $marked = [];

        foreach ($rows as $id => $row) {
            $config = json_decode((string) $row['config'], true);

            if (is_array($config) && is_string($config[$mark] ?? null)) {
                $marked[$config[$mark]] ??= $id;
            }
        }

        // A instituição no lugar da descrição do notório saber, achada pela marca ou pela pergunta de que depende.
        $missing = [];
        $knowledge = $marked['knowledge'] ?? null;
        $dependents = fn (?int $parent) => $parent ? array_keys(array_filter($rows, fn ($row) => $row['conditional_field'] === "field_{$parent}")) : [];
        $institution = $marked['knowledgeText'] ?? (array_values(array_filter($dependents($knowledge), fn ($id) => in_array($rows[$id]['field_type'], ['text', 'textarea'], true)))[0] ?? null);
        $institutionTitle = i::__(Services\RecognitionStep::INSTITUTION);

        if (!$knowledge || !$institution) {
            $missing[] = 'knowledgeInstitution';
        } elseif (trim((string) $rows[$institution]['title']) === 'Descrição curta do reconhecimento') {
            $config = json_decode((string) $rows[$institution]['config'], true);
            $conn->executeStatement(
                "UPDATE registration_field_configuration SET field_type = 'text', title = :title, description = :description, config = :config WHERE id = :id",
                [
                    'id' => $institution,
                    'title' => $institutionTitle,
                    'description' => i::__('Exemplo: Universidade Federal do Oeste – UFOE ou Instituto Federal do Oeste – IFOE'),
                    'config' => json_encode([...(is_array($config) ? $config : []), $mark => 'knowledgeText']),
                ]
            );
        } elseif (trim((string) $rows[$institution]['title']) !== $institutionTitle) {
            $missing[] = 'knowledgeInstitution';
        }

        // A data logo depois da instituição, com a mesma condição; o que vem depois na etapa desce uma posição.
        if (!$missing && !isset($marked['knowledgeDate'])) {
            $order = (int) $rows[$institution]['display_order'] + 1;
            $where = 'opportunity_id = :opportunity AND step_id = :step AND display_order >= :order';
            $params = ['opportunity' => $opportunity->id, 'step' => $rows[$institution]['step_id'], 'order' => $order];
            $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
            $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE {$where}", $params);

            $conn->executeStatement(
                "INSERT INTO registration_field_configuration
                    (id, opportunity_id, title, description, categories, required, field_type, field_options, max_size, display_order,
                     config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id)
                 SELECT nextval('registration_field_configuration_id_seq'), opportunity_id, :title, :description, categories, TRUE, 'date', '[]', NULL, :order,
                     :config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id
                 FROM registration_field_configuration WHERE id = :institution",
                [
                    'institution' => $institution,
                    'title' => i::__(Services\RecognitionStep::DATE),
                    'description' => i::__('Verifique a data no seu comprovante do Notório Saber.'),
                    'order' => $order,
                    'config' => json_encode([$mark => 'knowledgeDate']),
                ]
            );
        }

        // Os comprovantes com títulos próprios, achados pela pergunta de que dependem.
        foreach (['recognized' => 'Comprovação reconhecimento', 'knowledge' => 'Comprovação notório saber'] as $key => $title) {
            $files = isset($marked[$key]) ? $conn->fetchAllKeyValue(
                'SELECT id, title FROM registration_file_configuration WHERE opportunity_id = :opportunity AND conditional_field = :parent',
                ['opportunity' => $opportunity->id, 'parent' => "field_{$marked[$key]}"]
            ) : [];

            if (count($files) !== 1) {
                $missing[] = "{$key}File";
                continue;
            }

            $id = array_key_first($files);

            if (trim((string) $files[$id]) === 'Anexar documento comprobatório') {
                $conn->executeStatement('UPDATE registration_file_configuration SET title = :title WHERE id = :id', ['id' => $id, 'title' => i::__($title)]);
            } elseif (trim((string) $files[$id]) !== i::__($title)) {
                $missing[] = "{$key}File";
            }
        }

        foreach ($missing as $key) {
            App::i()->log->warning("mdc: etapa de reconhecimento não ajustada: {$key}");
        }
    },

    // O exemplo nos editais estadual e municipal e o complemento da legenda do benefício social; sem a oportunidade do
    // programa, fica pendente.
    'mdc: dá exemplo aos editais e completa a legenda do benefício social' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociativeIndexed(
            'SELECT id, config, description FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $update = fn (int $id, string $description) => $conn->executeStatement(
            'UPDATE registration_field_configuration SET description = :description WHERE id = :id',
            ['id' => $id, 'description' => $description]
        );
        $missing = [];

        // Os editais estadual e municipal, pelas marcas do portfólio; nota escrita de outro jeito fica como está.
        foreach (['stateCall', 'cityCall'] as $key) {
            $found = array_keys(array_filter($rows, fn ($row) => (json_decode((string) $row['config'], true)[Services\MasterPortfolio::MARK] ?? null) === $key));
            $note = i::__('Exemplo: Edital de Mestres da Cultura – 2009.');

            if (count($found) !== 1) {
                $missing[] = $key;
            } elseif (trim((string) $rows[$found[0]]['description']) === '') {
                $update($found[0], $note);
            } elseif (trim((string) $rows[$found[0]]['description']) !== $note) {
                $missing[] = $key;
            }
        }

        // A legenda do benefício social, pela frase de hoje.
        $socialOld = 'gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS).';
        $socialNew = 'gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS), como por exemplo: Bolsa Família, BPC, entre outros.';
        $old = array_keys(array_filter($rows, fn ($row) => str_ends_with(trim((string) $row['description']), $socialOld)));
        $new = array_filter($rows, fn ($row) => str_ends_with(trim((string) $row['description']), $socialNew));

        if (count($old) === 1) {
            $update($old[0], substr(trim((string) $rows[$old[0]]['description']), 0, -strlen($socialOld)) . $socialNew);
        } elseif (!$new) {
            $missing[] = 'socialLegend';
        }

        foreach ($missing as $key) {
            App::i()->log->warning("mdc: etapa de premiações não ajustada: {$key}");
        }
    },

    // O festejo da mestra pergunta "Onde acontece?" uma vez, com estado e cidade pela pergunta de município do core;
    // a cidade da mestra recebe a marca antes. Sem a oportunidade do programa, fica pendente.
    'mdc: pergunta uma vez onde acontece o festejo da mestra, com a lista de cidades' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $mark = Services\MasterPortfolio::MARK;
        $place = Services\MasterFestivityPlace::class;
        $brazil = 'Brasil';
        $other = 'Outro país';
        $conn = App::i()->conn;

        // No Brasil, "Cidade, UF" na pergunta de município; fora, "País, cidade" no texto.
        $convertAnswers = function (int $country, int $state, int $city) use ($opportunity, $conn, $brazil, $other) {
            $ufs = [
                'Acre' => 'AC', 'Alagoas' => 'AL', 'Amapá' => 'AP', 'Amazonas' => 'AM', 'Bahia' => 'BA', 'Ceará' => 'CE',
                'Distrito Federal' => 'DF', 'Espírito Santo' => 'ES', 'Goiás' => 'GO', 'Maranhão' => 'MA', 'Mato Grosso' => 'MT',
                'Mato Grosso do Sul' => 'MS', 'Minas Gerais' => 'MG', 'Pará' => 'PA', 'Paraíba' => 'PB', 'Paraná' => 'PR',
                'Pernambuco' => 'PE', 'Piauí' => 'PI', 'Rio de Janeiro' => 'RJ', 'Rio Grande do Norte' => 'RN',
                'Rio Grande do Sul' => 'RS', 'Rondônia' => 'RO', 'Roraima' => 'RR', 'Santa Catarina' => 'SC', 'São Paulo' => 'SP',
                'Sergipe' => 'SE', 'Tocantins' => 'TO',
            ];
            $rows = $conn->fetchAllAssociative(
                'SELECT m.object_id, m.key, m.value FROM registration_meta m JOIN registration r ON r.id = m.object_id
                    WHERE r.opportunity_id = :opportunity AND m.key IN (:keys)',
                ['opportunity' => $opportunity->id, 'keys' => ["field_{$country}", "field_{$state}", "field_{$city}"]],
                ['keys' => ArrayParameterType::STRING]
            );
            $answers = [];

            foreach ($rows as $row) {
                $answers[$row['object_id']][$row['key']] = trim((string) $row['value']);
            }

            $write = function (int $registration, int $field, ?string $value) use ($conn) {
                $conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration, 'key' => "field_{$field}"]);

                if ($value !== null && $value !== '') {
                    $conn->insert('registration_meta', [
                        'id' => $conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                        'object_id' => $registration, 'key' => "field_{$field}", 'value' => $value,
                    ]);
                }
            };

            foreach ($answers as $registration => $answer) {
                $countryName = $answer["field_{$country}"] ?? '';
                $cityName = $answer["field_{$city}"] ?? '';

                if ($countryName === '') {
                    continue;
                }

                if (mb_strtolower($countryName) === mb_strtolower($brazil)) {
                    $uf = $ufs[$answer["field_{$state}"] ?? ''] ?? null;
                    $write($registration, $country, $brazil);
                    $write($registration, $state, $uf && $cityName !== '' ? json_encode("{$cityName}, {$uf}") : null);
                    $write($registration, $city, null);
                } else {
                    $write($registration, $country, $other);
                    $write($registration, $state, null);
                    $write($registration, $city, implode(', ', array_filter([$countryName, $cityName])));
                }
            }
        };

        // As três perguntas antigas viram país, estado e cidade, e cidade fora do Brasil; devolve o que não achou.
        $apply = function () use ($opportunity, $conn, $mark, $place, $brazil, $other, $convertAnswers): array {
            // A pergunta de município única ganha a marca de cidade da mestra.
            if (!$cityOfTheMaster = Services\MasterAddress::cityIdOf($opportunity)) {
                return ['city'];
            }

            $cityConfig = json_decode((string) $conn->fetchOne('SELECT config FROM registration_field_configuration WHERE id = :id', ['id' => $cityOfTheMaster]), true);
            $cityConfig = is_array($cityConfig) ? $cityConfig : [];

            if (($cityConfig[Services\AddressRegion::MARK] ?? null) !== Services\MasterAddress::CITY) {
                $conn->executeStatement(
                    'UPDATE registration_field_configuration SET config = :config WHERE id = :id',
                    ['id' => $cityOfTheMaster, 'config' => json_encode([...$cityConfig, Services\AddressRegion::MARK => Services\MasterAddress::CITY])]
                );
            }

            $rows = $conn->fetchAllAssociativeIndexed(
                'SELECT id, field_type, title, config, conditional_field FROM registration_field_configuration WHERE opportunity_id = :id',
                ['id' => $opportunity->id]
            );
            $marked = [];

            foreach ($rows as $id => $row) {
                $key = json_decode((string) $row['config'], true)[$mark] ?? null;

                if (is_string($key)) {
                    $marked[$key] ??= $id;
                }
            }

            if (isset($marked['festivityCountry'], $marked['festivityPlace'], $marked['festivityAbroad'])) {
                return [];
            }

            $festivity = $marked['festivity'] ?? null;
            // O país é a pergunta de texto do festejo sem marca; com mais de uma, a de título "Onde acontece? País".
            $texts = $festivity ? array_filter($rows, fn ($row, $id) => $row['field_type'] === 'text' && $row['conditional_field'] === "field_{$festivity}"
                && !in_array($id, [$marked['festivityName'] ?? null, $marked['festivityCity'] ?? null], true), ARRAY_FILTER_USE_BOTH) : [];
            $country = count($texts) === 1
                ? array_key_first($texts)
                : (array_keys(array_filter($texts, fn ($row) => trim((string) $row['title']) === 'Onde acontece? País'))[0] ?? null);
            $state = $marked['festivityState'] ?? null;
            $city = $marked['festivityCity'] ?? null;

            if (!$country || !$state || !$city) {
                return array_keys(array_filter(['festivityCountry' => $country, 'festivityPlace' => $state, 'festivityAbroad' => $city], fn ($id) => !$id));
            }

            $convertAnswers($country, $state, $city);

            $update = fn (int $id, array $values) => $conn->executeStatement(
                'UPDATE registration_field_configuration SET ' . implode(', ', array_map(fn ($column) => "{$column} = :{$column}", array_keys($values))) . ' WHERE id = :id',
                ['id' => $id, ...$values],
                ['required' => ParameterType::BOOLEAN, 'conditional' => ParameterType::BOOLEAN]
            );
            $update($country, [
                'field_type' => 'select', 'title' => i::__($place::COUNTRY), 'description' => '', 'required' => true,
                'field_options' => json_encode([$brazil, $other]),
                'config' => json_encode(['viewMode' => 'radio', $mark => 'festivityCountry']),
            ]);
            $update($state, [
                'field_type' => Services\MasterAddress::TYPE, 'title' => i::__($place::PLACE), 'description' => '', 'required' => true,
                'field_options' => '[]', 'conditional' => true, 'conditional_field' => "field_{$country}", 'conditional_value' => $brazil,
                'config' => json_encode([$mark => 'festivityPlace']),
            ]);
            $update($city, [
                'field_type' => 'text', 'title' => i::__($place::ABROAD), 'description' => '', 'required' => true,
                'conditional' => true, 'conditional_field' => "field_{$country}", 'conditional_value' => $other,
                'config' => json_encode([$mark => 'festivityAbroad']),
            ]);

            return [];
        };

        foreach ($apply() as $missing) {
            App::i()->log->warning("mdc: lugar do festejo da mestra não ajustado: {$missing}");
        }
    },

    // Mini-biografia, vídeo e links do portfólio opcionais; o termo da LGPD segue obrigatório. Sem a oportunidade do
    // programa, fica pendente.
    'mdc: deixa opcionais a mini-biografia, o vídeo e os links do portfólio' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        // Cada pergunta achada pelo campo do agente que grava.
        $optional = ['longDescription', '@videos', '@links'];
        $conn = App::i()->conn;
        $found = [];

        foreach ($conn->fetchAllAssociative(
            "SELECT id, config FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = 'agent-owner-field'",
            ['id' => $opportunity->id]
        ) as $row) {
            $entityField = json_decode((string) $row['config'], true)['entityField'] ?? null;

            if (in_array($entityField, $optional, true)) {
                $found[$entityField][] = (int) $row['id'];
            }
        }

        if ($found) {
            $conn->executeStatement(
                'UPDATE registration_field_configuration SET required = FALSE WHERE id IN (:ids)',
                ['ids' => array_merge(...array_values($found))],
                ['ids' => ArrayParameterType::INTEGER]
            );
        }

        foreach (array_diff($optional, array_keys($found)) as $missing) {
            App::i()->log->warning("mdc: pergunta do portfólio não achada: {$missing}");
        }
    },

    // Cada rede social do portfólio explica o que informar; a nota geral do Instagram ganha a dica dele e nota escrita
    // de outro jeito fica como está. Sem a oportunidade do programa, fica pendente.
    'mdc: explica o que informar em cada rede social do portfólio' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $i = fn (string $text) => i::__($text);
        $hints = [
            'instagram' => $i('No Instagram, informe só o nome do perfil, como @seuperfil.'),
            'twitter' => $i('Informe só o nome do perfil, sem o @, como seuperfil.'),
            'facebook' => $i('Informe o nome da página ou do perfil, como seuperfil, ou o link facebook.com/seuperfil.'),
            'vimeo' => $i('Informe só o nome do canal, como seucanal.'),
            'youtube' => $i('Informe só o nome do canal, como @seucanal.'),
            'linkedin' => $i('Informe o seu perfil pessoal, como linkedin.com/in/seuperfil.'),
            'spotify' => $i('Cole o link do artista, do álbum ou da playlist no Spotify.'),
            'pinterest' => $i('Informe só o nome do perfil, como seuperfil.'),
            'tiktok' => $i('Informe só o nome do perfil, como @seuperfil.'),
            'fediverso' => $i('Cole o link completo do perfil, como https://mastodon.social/@seuperfil.'),
        ];
        $generalNote = 'Redes sociais: preencha só as que você usa, com o endereço ou o nome de usuário.';
        $conn = App::i()->conn;
        $found = [];

        foreach ($conn->fetchAllAssociative(
            "SELECT id, config, description FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = 'agent-owner-field'",
            ['id' => $opportunity->id]
        ) as $row) {
            $network = json_decode((string) $row['config'], true)['entityField'] ?? null;

            if (!isset($hints[$network])) {
                continue;
            }

            $found[] = $network;
            $description = trim((string) $row['description']);

            if ($description === '' || $description === $generalNote) {
                $conn->executeStatement('UPDATE registration_field_configuration SET description = :description WHERE id = :id', [
                    'id' => $row['id'],
                    'description' => $description === '' ? $hints[$network] : "{$description} {$hints[$network]}",
                ]);
            }
        }

        foreach (array_diff(array_keys($hints), $found) as $missing) {
            App::i()->log->warning("mdc: rede social do portfólio não achada: {$missing}");
        }
    },

    // Nas inscrições enviadas do programa com a resposta de fotos ou vídeos vazia, a resposta passa a ter as fotos e os
    // vídeos do perfil. Sem a oportunidade das mestras, fica pendente.
    'mdc: guarda nas inscrições enviadas os vídeos e as fotos do perfil' => function () {
        if (!(new Services\FixedOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $app->disableAccessControl();

        try {
            foreach ((new Services\ProgramOpportunities)->configured() as $program) {
                if (!$opportunity = $program->get()) {
                    continue;
                }

                $fields = $conn->fetchAllKeyValue(
                    "SELECT id, config::json->>'entityField' FROM registration_field_configuration
                        WHERE opportunity_id = :id AND field_type = 'agent-owner-field' AND config::json->>'entityField' IN ('@gallery', '@videos')",
                    ['id' => $opportunity->id]
                );

                if (!$fields) {
                    continue;
                }

                // As respostas vazias de fotos e vídeos das inscrições enviadas, agrupadas pelo agente.
                $empty = $conn->fetchAllAssociative(
                    "SELECT r.id AS registration, r.agent_id AS agent, f.id AS field
                       FROM registration r
                       CROSS JOIN unnest(CAST(:fields AS int[])) AS f(id)
                       LEFT JOIN registration_meta m ON m.object_id = r.id AND m.key = 'field_' || f.id
                      WHERE r.opportunity_id = :id AND r.status > 0 AND COALESCE(trim(m.value), '') IN ('', '[]', 'null')
                      ORDER BY r.agent_id",
                    ['id' => $opportunity->id, 'fields' => '{' . implode(',', array_map('intval', array_keys($fields))) . '}']
                );
                $agent = null;

                foreach ($empty as $index => $row) {
                    if ($index > 0 && $index % 50 === 0) {
                        $app->em->clear();
                        $agent = null;
                    }

                    if ($agent?->id !== (int) $row['agent']) {
                        $agent = $app->repo('Agent')->find((int) $row['agent']);
                    }

                    if (!$agent) {
                        continue;
                    }

                    $key = "field_{$row['field']}";

                    // No formato que o campo do agente grava na resposta.
                    $items = $fields[$row['field']] === '@videos'
                        ? array_map(fn ($video) => ['id' => $video->id, 'title' => $video->title, 'value' => $video->value, 'group' => $video->group], $agent->getMetaLists('videos') ?: [])
                        : array_map(fn ($file) => ['id' => $file->id, 'name' => $file->name, 'url' => $file->url, 'description' => $file->description], $agent->getFiles('gallery') ?: []);

                    if (!$items) {
                        continue;
                    }

                    $conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $row['registration'], 'key' => $key]);
                    $conn->insert('registration_meta', [
                        'id' => $conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                        'object_id' => $row['registration'],
                        'key' => $key,
                        'value' => json_encode(array_values($items)),
                    ]);
                }
            }
        } finally {
            $app->enableAccessControl();
        }
    },

    // A pergunta da classificação do festejo explica segmentos e tipologias; nota escrita de outro jeito fica como está.
    // Sem a oportunidade dos festejos, fica pendente.
    'mdc: explica a classificação do festejo na pergunta' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociative(
            'SELECT id, description FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = :type',
            ['id' => $opportunity->id, 'type' => Services\FestivityClassificationField::SLUG]
        );

        if (!$rows) {
            App::i()->log->warning('mdc: pergunta da classificação do festejo não achada');
            return;
        }

        foreach ($rows as $row) {
            if (trim((string) $row['description']) === '') {
                $conn->executeStatement('UPDATE registration_field_configuration SET description = :description WHERE id = :id', [
                    'id' => $row['id'],
                    'description' => i::__('O Festejo será classificado em Segmentos e Tipologias. Selecione o segmento do seu festejo. Após selecionar um dos segmentos, você poderá classificar o seu Festejo em até duas Tipologias. Caso não identifique a opção que melhor se enquadre, você poderá indicar a melhor tipologia no campo "Outra tipologia". A sua proposta passará pela etapa de moderação da equipe do Calendário dos Festejos, para fins de padronização.'),
                ]);
            }
        }
    },

    // A pergunta de onde o festejo é realizado vai para a etapa da localização, logo antes do território; as perguntas
    // são achadas pela marca do evento. Sem a oportunidade dos festejos, fica pendente.
    'mdc: leva o tipo de local do festejo para a etapa de localização' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $marked = [];

        foreach ($conn->fetchAllAssociative(
            'SELECT id, step_id, display_order, config FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        ) as $row) {
            $key = json_decode((string) $row['config'], true)['mdcEventKey'] ?? null;

            if (in_array($key, ['mdcFestejoTipoLocal', 'mdcFestejoTerritorio'], true)) {
                $marked[$key] = $row;
            }
        }

        if (count($marked) !== 2) {
            App::i()->log->warning('mdc: perguntas do local e do território do festejo não achadas');
            return;
        }

        ['mdcFestejoTipoLocal' => $place, 'mdcFestejoTerritorio' => $territory] = $marked;

        if ($place['step_id'] === $territory['step_id']) {
            return;
        }

        $params = ['opportunity' => $opportunity->id, 'step' => $territory['step_id'], 'order' => $territory['display_order']];
        $where = 'opportunity_id = :opportunity AND step_id = :step AND display_order >= :order';
        $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
        $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
        $conn->executeStatement(
            'UPDATE registration_field_configuration SET step_id = :step, display_order = :order WHERE id = :id',
            ['id' => $place['id'], 'step' => $territory['step_id'], 'order' => $territory['display_order']]
        );
    },

    // A região no perfil das mestras aprovadas, tirada da UF já publicada.
    'mdc: publica a região das mestras aprovadas' => function () {
        $conn = App::i()->conn;
        $uf = Services\MasterPublicData::UF;
        $regionKey = Services\MasterPublicData::REGION;
        $rows = $conn->fetchAllKeyValue(
            'SELECT m.object_id, m.value FROM agent_meta m
                WHERE m.key = :uf AND m.value <> \'\'
                AND NOT EXISTS (SELECT 1 FROM agent_meta x WHERE x.object_id = m.object_id AND x.key = :region AND x.value <> \'\')',
            ['uf' => $uf, 'region' => $regionKey]
        );
        $filled = 0;

        foreach ($rows as $agent => $state) {
            if (($region = Services\AddressRegion::of((string) $state)) === '') {
                continue;
            }

            $conn->executeStatement('DELETE FROM agent_meta WHERE object_id = :id AND key = :key', ['id' => $agent, 'key' => $regionKey]);
            $conn->insert('agent_meta', [
                'id' => $conn->fetchOne("SELECT nextval('agent_meta_id_seq')"),
                'object_id' => $agent,
                'key' => $regionKey,
                'value' => $region,
            ]);
            $filled++;
        }

        App::i()->log->info("mdc: região publicada em {$filled} perfis");
    },

    // A etapa da localização fica com o endereço no modelo da Rede, o território e o local; a seção, o período e a
    // agenda vão para a etapa nova Calendário e Agenda. O território "Outro" vira "Outro (informar)" nas respostas, nos
    // eventos e nas versões aprovadas. Sem a oportunidade dos festejos, fica pendente.
    'mdc: separa a localização da agenda no formulário do festejo' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $rows = $conn->fetchAllAssociative(
            'SELECT id, step_id, display_order, field_type, title, field_options, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY display_order, id',
            ['id' => $opportunity->id]
        );
        $found = [];

        foreach ($rows as $row) {
            $key = (json_decode((string) $row['config'], true) ?: [])[Services\FestivityPublication::EVENT_KEY] ?? null;
            $name = match (true) {
                $row['field_type'] === Services\FestivityAgendaField::SLUG => 'agenda',
                $row['field_type'] === Services\FestivityPeriodField::SLUG => 'period',
                $key === Services\FestivityFields::TERRITORY => 'territory',
                $key === Services\FestivityFields::VENUE => 'place',
                default => null,
            };

            if ($name) {
                $found[$name] ??= $row;
            }
        }

        // A seção é a última antes do período, na etapa dele.
        foreach ($rows as $row) {
            if (isset($found['period']) && $row['field_type'] === 'section' && $row['step_id'] === $found['period']['step_id'] && $row['display_order'] < $found['period']['display_order']) {
                $found['section'] = $row;
            }
        }

        if (count($found) !== 5) {
            $app->log->warning('mdc: formulário do festejo sem a seção, a agenda, o período, o território ou o local; localização não separada');
            return;
        }

        ['section' => $section, 'agenda' => $agenda, 'period' => $period, 'territory' => $territory, 'place' => $place] = $found;

        if ($period['step_id'] !== $territory['step_id']) {
            return;
        }

        $conn->transactional(function () use ($conn, $opportunity, $section, $agenda, $period, $territory, $place) {
            $stepId = (int) $territory['step_id'];
            $step = $conn->fetchAssociative('SELECT name, display_order FROM registration_step WHERE id = :id', ['id' => $stepId]);
            $params = ['opportunity' => $opportunity->id, 'step' => $stepId];
            $items = $conn->fetchAllAssociative(
                "SELECT 'field' AS kind, id, display_order FROM registration_field_configuration WHERE opportunity_id = :opportunity AND step_id = :step
                 UNION ALL
                 SELECT 'file' AS kind, id, display_order FROM registration_file_configuration WHERE opportunity_id = :opportunity AND step_id = :step
                 ORDER BY display_order, kind, id",
                $params
            );
            $first = min(array_column($items, 'display_order'));
            $later = ['opportunity' => $opportunity->id, 'order' => $step['display_order']];
            $laterSteps = 'opportunity_id = :opportunity AND step_id IN (SELECT id FROM registration_step WHERE opportunity_id = :opportunity AND display_order > :order)';
            $laterFirst = $conn->fetchOne(
                "SELECT min(display_order) FROM (SELECT display_order FROM registration_field_configuration WHERE {$laterSteps}
                 UNION ALL SELECT display_order FROM registration_file_configuration WHERE {$laterSteps}) AS later",
                $later
            );

            $conn->executeStatement(
                'UPDATE registration_step SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order > :order',
                ['opportunity' => $opportunity->id, 'order' => $step['display_order']]
            );
            $calendar = (int) $conn->fetchOne("SELECT nextval('registration_step_seq')");
            $conn->executeStatement(
                "INSERT INTO registration_step (id, name, display_order, opportunity_id, metadata, create_timestamp, update_timestamp)
                 VALUES (:id, :name, :order, :opportunity, '{}', NOW(), NOW())",
                ['id' => $calendar, 'name' => i::__('Calendário e Agenda'), 'order' => $step['display_order'] + 1, 'opportunity' => $opportunity->id]
            );

            if ($step['name'] === 'Localização e agenda') {
                $conn->executeStatement('UPDATE registration_step SET name = :name WHERE id = :id', ['id' => $stepId, 'name' => i::__('Localização')]);
            }

            // Pergunta nova na etapa, com as categorias, faixas e tipos de proponente do território.
            $create = function (string $title, string $type, bool $required, array $options = [], array $config = [], ?int $maxSize = null, ?array $condition = null) use ($conn, $territory): int {
                $id = (int) $conn->fetchOne("SELECT nextval('registration_field_configuration_id_seq')");
                $conn->executeStatement(
                    "INSERT INTO registration_field_configuration
                        (id, opportunity_id, step_id, title, description, categories, required, field_type, field_options, max_size,
                         display_order, config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types)
                     SELECT :id, opportunity_id, step_id, :title, '', categories, :required, :type, :options, :max_size,
                         0, :config, :conditional, :conditional_field, :conditional_value, registration_ranges, proponent_types
                     FROM registration_field_configuration WHERE id = :territory",
                    [
                        'id' => $id,
                        'territory' => $territory['id'],
                        'title' => $title,
                        'required' => $required,
                        'type' => $type,
                        'options' => json_encode($options, JSON_UNESCAPED_UNICODE),
                        'max_size' => $maxSize,
                        'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
                        'conditional' => (bool) $condition,
                        'conditional_field' => $condition[0] ?? null,
                        'conditional_value' => $condition[1] ?? null,
                    ],
                    ['required' => ParameterType::BOOLEAN, 'conditional' => ParameterType::BOOLEAN]
                );

                return $id;
            };

            $block = [Services\Moderation::BLOCK => 'endereco'];
            $toInform = 'Outro (informar)';
            $newSection = $create(i::__('Onde acontece o seu Festejo'), 'section', false);
            $country = $create(i::__('País'), 'select', true, ['Brasil', $toInform], ['viewMode' => 'select'] + $block);
            $countryOther = $create(i::__('Informe o país'), 'text', true, maxSize: 56, condition: ["field_{$country}", $toInform]);
            $region = $create(i::__('Região'), 'select', true, Services\AddressRegion::REGIONS, [Services\AddressRegion::MARK => Services\AddressRegion::REGION] + $block, condition: ["field_{$country}", 'Brasil']);
            $city = $create(i::__('Estado e cidade'), Services\MasterAddress::TYPE, true, config: [Services\AddressRegion::MARK => Services\MasterAddress::CITY] + $block, condition: ["field_{$country}", 'Brasil']);
            $territoryOther = $create(i::__('Informe o Território'), 'text', true, maxSize: 255, condition: ["field_{$territory['id']}", $toInform]);

            $options = array_map(fn ($option) => $option === 'Outro' ? $toInform : $option, json_decode((string) $territory['field_options'], true) ?: []);
            $conn->executeStatement('UPDATE registration_field_configuration SET field_options = :options WHERE id = :id', [
                'id' => $territory['id'],
                'options' => json_encode($options, JSON_UNESCAPED_UNICODE),
            ]);

            // título antigo => título novo; pergunta com outro título fica como está.
            foreach ([
                [$territory, 'Território em que o festejo é realizado', i::__('Território')],
                [$place, 'Onde o festejo é realizado', i::__('Local de realização do Festejo')],
                [$section, 'Quando e onde acontece', i::__('Calendário e Agenda')],
            ] as [$row, $old, $new]) {
                if (trim((string) $row['title']) === $old) {
                    $conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id = :id', ['id' => $row['id'], 'title' => $new]);
                }
            }

            // Posições seguidas: a Localização, depois o Calendário e Agenda; as etapas seguintes descem.
            $calendarIds = [$section['id'], $period['id'], $agenda['id']];
            $others = array_filter($items, fn ($item) => $item['kind'] === 'file' || !in_array($item['id'], [...$calendarIds, $territory['id'], $place['id']]));
            $fields = fn (int ...$ids) => array_map(fn ($id) => ['kind' => 'field', 'id' => $id], $ids);
            $location = [...$fields($newSection, $country, $countryOther, $region, $city, (int) $territory['id'], $territoryOther, (int) $place['id']), ...$others];
            $shift = $laterFirst === null || $laterFirst === false ? 0 : $first + count($location) + count($calendarIds) - (int) $laterFirst;

            if ($shift > 0) {
                $shifted = ['opportunity' => $opportunity->id, 'order' => $step['display_order'] + 1, 'shift' => $shift];
                $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + :shift WHERE {$laterSteps}", $shifted);
                $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + :shift WHERE {$laterSteps}", $shifted);
            }

            $position = $first;

            foreach ([[$stepId, $location], [$calendar, $fields(...$calendarIds)]] as [$target, $list]) {
                foreach ($list as $item) {
                    $table = $item['kind'] === 'file' ? 'registration_file_configuration' : 'registration_field_configuration';
                    $conn->executeStatement("UPDATE {$table} SET step_id = :step, display_order = :order WHERE id = :id", ['id' => $item['id'], 'step' => $target, 'order' => $position++]);
                }
            }

            $territoryName = "field_{$territory['id']}";
            $conn->executeStatement('UPDATE registration_meta SET value = :new WHERE key = :key AND value = :old', ['key' => $territoryName, 'old' => 'Outro', 'new' => $toInform]);
            $conn->executeStatement('UPDATE event_meta SET value = :new WHERE key = :key AND value = :old', ['key' => Services\FestivityFields::TERRITORY, 'old' => 'Outro', 'new' => $toInform]);

            $versions = $conn->fetchAllKeyValue(
                'SELECT m.id, m.value FROM registration_meta m JOIN registration r ON r.id = m.object_id WHERE r.opportunity_id = :opportunity AND m.key = :key',
                ['opportunity' => $opportunity->id, 'key' => Services\ApprovedVersion::FESTIVITY]
            );

            foreach ($versions as $id => $value) {
                $version = json_decode((string) $value, true);
                $before = $version;

                if (($version['fields'][Services\FestivityFields::TERRITORY] ?? null) === 'Outro') {
                    $version['fields'][Services\FestivityFields::TERRITORY] = $toInform;
                }

                if (($version['answers'][$territoryName] ?? null) === 'Outro') {
                    $version['answers'][$territoryName] = $toInform;
                }

                if ($version !== $before) {
                    $conn->executeStatement('UPDATE registration_meta SET value = :value WHERE id = :id', ['id' => $id, 'value' => json_encode($version, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                }
            }

            // A atualização aberta do festejo aprovado ganha o endereço; onde o território está aberto, o "Informe".
            $open = $conn->fetchAllAssociative(
                "SELECT id, status, editable_fields FROM registration
                 WHERE opportunity_id = :opportunity AND COALESCE(editable_fields::text, '[]') NOT IN ('[]', '{}', 'null', '\"\"')",
                ['opportunity' => $opportunity->id]
            );

            foreach ($open as $row) {
                $editable = json_decode((string) $row['editable_fields'], true);

                if (!is_array($editable)) {
                    continue;
                }

                $editable = array_values($editable);
                $added = (int) $row['status'] === Registration::STATUS_APPROVED
                    ? ["field_{$country}", "field_{$countryOther}", "field_{$region}", "field_{$city}"]
                    : [];

                if (in_array($territoryName, $editable, true)) {
                    $added[] = "field_{$territoryOther}";
                }

                $merged = array_values(array_unique([...$editable, ...$added]));

                if ($merged !== $editable) {
                    $conn->executeStatement('UPDATE registration SET editable_fields = :fields WHERE id = :id', ['id' => $row['id'], 'fields' => json_encode($merged)]);
                }
            }

            $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
            $visible["field_{$country}"] = 'true';
            $visible["field_{$city}"] = 'true';
            $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                'id' => $opportunity->id,
                'fields' => json_encode($visible, JSON_UNESCAPED_UNICODE),
            ]);
        });
    },

    // As notas do período e da agenda do festejo, em parágrafos; nota escrita de outro jeito fica como está. Sem a
    // oportunidade dos festejos, fica pendente.
    'mdc: explica o período e a agenda do festejo' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        // tipo => [nota antiga, nota nova]
        $notes = [
            Services\FestivityPeriodField::SLUG => [
                'A periodicidade e o mês, ou os meses, de sempre.',
                i::__('Indique a periodicidade de realização do festejo.'),
            ],
            Services\FestivityAgendaField::SLUG => [
                'Os períodos em que o festejo acontece, cada um com a data, o horário e o local.',
                i::__("Apresente na Agenda de Festejo a programação composta por data, horário e local de realização do seu Festejo. Se o seu festejo acontece mensalmente, indique a programação de cada mês*.\n\nMantenha a sua agenda sempre atualizada, isso conta para o engajamento do seu festejo no nosso calendário.\n\n*Você poderá reprogramar ou ajustar a agenda sempre que necessário."),
            ],
        ];

        foreach ($notes as $type => [$old, $new]) {
            $rows = $conn->fetchAllAssociative(
                'SELECT id, description FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = :type',
                ['id' => $opportunity->id, 'type' => $type]
            );

            if (!$rows) {
                App::i()->log->warning("mdc: pergunta {$type} do festejo não achada");
            }

            foreach ($rows as $row) {
                if (in_array(trim((string) $row['description']), ['', $old], true)) {
                    $conn->executeStatement('UPDATE registration_field_configuration SET description = :description WHERE id = :id', ['id' => $row['id'], 'description' => $new]);
                }
            }
        }
    },

    // A árvore da economia criativa do festejo já carregada ganha o segmento, depois de Cultura Alimentar / Gastronomia,
    // com as atividades. Árvore vazia ou segmento já existente ficam como estão.
    'mdc: acrescenta o segmento Culturas Tradicionais e Populares à economia do festejo' => function () {
        $conn = App::i()->em->getConnection();
        $tree = Node::TREE_FESTIVITY_ECONOMY;
        $name = 'Culturas Tradicionais e Populares';

        if (!$conn->fetchOne('SELECT 1 FROM mdc_tree_node WHERE tree = ? LIMIT 1', [$tree])
            || $conn->fetchOne('SELECT 1 FROM mdc_tree_node WHERE tree = ? AND parent_id IS NULL AND name = ?', [$tree, $name])) {
            return;
        }

        $after = $conn->fetchOne("SELECT display_order FROM mdc_tree_node WHERE tree = ? AND parent_id IS NULL AND name = 'Cultura Alimentar / Gastronomia'", [$tree]);
        $order = $after === false
            ? (int) $conn->fetchOne('SELECT COALESCE(max(display_order), 0) FROM mdc_tree_node WHERE tree = ? AND parent_id IS NULL', [$tree]) + 1
            : (int) $after + 1;
        $activities = [
            'Mestras e Mestres',
            'Grupos de Danças Populares',
            'Grupos de Folguedos Populares',
            'Trios de Forró',
            'Fanfarras Populares',
            'Grupos de Músicas Populares',
            'Grupos das Culturas dos Povos e Comunidades Tradicionais',
        ];

        $conn->beginTransaction();

        try {
            $conn->executeStatement('UPDATE mdc_tree_node SET display_order = display_order + 1 WHERE tree = ? AND parent_id IS NULL AND display_order >= ?', [$tree, $order]);

            $segment = new Node;
            $segment->tree = $tree;
            $segment->name = $name;
            $segment->displayOrder = $order;
            $segment->save(true);

            foreach ($activities as $position => $activity) {
                $node = new Node;
                $node->parent = $segment;
                $node->name = $activity;
                $node->displayOrder = $position + 1;
                $node->save(true);
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    },

    // O anexo que depende da pergunta da lei do festejo passa a se chamar Reconhecimento legislação; título trocado à
    // mão fica como está. Sem a oportunidade dos festejos, fica pendente.
    'mdc: dá ao anexo da lei do festejo o título Reconhecimento legislação' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $title = i::__('Reconhecimento legislação');
        $files = $conn->fetchAllKeyValue(
            "SELECT a.id, a.title FROM registration_file_configuration a
             JOIN registration_field_configuration f ON a.conditional_field = 'field_' || f.id AND f.opportunity_id = a.opportunity_id
             WHERE a.opportunity_id = :id AND f.config::jsonb ->> :key = :law",
            ['id' => $opportunity->id, 'key' => Services\FestivityPublication::EVENT_KEY, 'law' => Services\FestivityFields::LAW]
        );

        if (!$files) {
            App::i()->log->warning('mdc: anexo da lei do festejo não achado');
            return;
        }

        foreach ($files as $id => $current) {
            if (trim((string) $current) === 'Arquivo da lei') {
                $conn->executeStatement('UPDATE registration_file_configuration SET title = :title WHERE id = :id', ['id' => $id, 'title' => $title]);
            } elseif (trim((string) $current) !== $title) {
                App::i()->log->warning('mdc: anexo da lei do festejo com outro título; título mantido');
            }
        }
    },

    // A pergunta das Mestras e Mestres do festejo leva o nome da Rede Nacional e pede pelo menos uma Mestra ou um
    // Mestre; título ou nota trocados à mão ficam como estão. Sem a oportunidade dos festejos, fica pendente.
    'mdc: dá o nome da Rede Nacional à pergunta das Mestras e Mestres do festejo' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociative(
            'SELECT id, title, description FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = :type',
            ['id' => $opportunity->id, 'type' => Services\FestivityMastersField::SLUG]
        );

        if (!$rows) {
            App::i()->log->warning('mdc: pergunta das Mestras e Mestres do festejo não achada');
            return;
        }

        // coluna => [textos antigos, texto novo]
        $texts = [
            'title' => [['Mestras e Mestres da Rede no festejo'], i::__('Mestras e Mestres da Rede Nacional no Festejo')],
            'description' => [
                ['', 'Busque pelo nome as mestras e os mestres da Rede que participam do festejo. Quem ainda não está na Rede pode ser citado no "Sobre".'],
                i::__('Indique pelo menos uma Mestra ou um Mestre da Rede Nacional que participe do Festejo. Busque pelo nome. Se a Mestra ou Mestre não tiver cadastro na Rede, você poderá citá-la(lo) no campo “Sobre”.'),
            ],
        ];

        foreach ($rows as $row) {
            foreach ($texts as $column => [$old, $new]) {
                if (in_array(trim((string) $row[$column]), $old, true)) {
                    $conn->executeStatement("UPDATE registration_field_configuration SET {$column} = :value WHERE id = :id", ['id' => $row['id'], 'value' => $new]);
                }
            }
        }
    },

    // A seção das fontes de fomento do festejo passa a se chamar Fontes de Fomento e pergunta primeiro se o festejo
    // conta ou já contou com fomento público; as perguntas de cada fonte só aparecem no "Sim". Título trocado à mão fica
    // como está. Sem a oportunidade dos festejos, fica pendente.
    'mdc: pergunta antes das fontes de fomento do festejo se ele conta ou já contou com fomento público' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $rows = $conn->fetchAllAssociative(
            'SELECT id, step_id, display_order, field_type, title, conditional, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY display_order, id',
            ['id' => $opportunity->id]
        );
        $keys = array_keys(Services\FestivityFields::fundingSources());
        $sources = array_values(array_filter($rows, fn ($row) => in_array((json_decode((string) $row['config'], true) ?: [])[Services\FestivityPublication::EVENT_KEY] ?? null, $keys, true)));

        if (count($sources) !== count($keys)) {
            $app->log->warning('mdc: perguntas das fontes de fomento do festejo não achadas');
            return;
        }

        if (array_filter($sources, fn ($row) => $row['conditional'])) {
            return;
        }

        $first = $sources[0];
        $section = null;

        // A seção é a última antes da primeira fonte, na etapa dela.
        foreach ($rows as $row) {
            if ($row['field_type'] === 'section' && $row['step_id'] === $first['step_id'] && $row['display_order'] < $first['display_order']) {
                $section = $row;
            }
        }

        $conn->transactional(function () use ($conn, $opportunity, $sources, $first, $section) {
            if ($section && trim((string) $section['title']) === 'Recursos públicos') {
                $conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id = :id', ['id' => $section['id'], 'title' => i::__('Fontes de Fomento')]);
            }

            // A pergunta entra na posição da primeira fonte; o que vem depois desce uma posição.
            $order = (int) $first['display_order'];
            $params = ['opportunity' => $opportunity->id, 'order' => $order];
            $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $params);
            $conn->executeStatement('UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $params);

            $id = (int) $conn->fetchOne("SELECT nextval('registration_field_configuration_id_seq')");
            $conn->executeStatement(
                "INSERT INTO registration_field_configuration
                    (id, opportunity_id, step_id, title, description, categories, required, field_type, field_options, max_size,
                     display_order, config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types)
                 SELECT :id, opportunity_id, step_id, :title, '', categories, TRUE, 'select', :options, NULL,
                     :order, '{}', FALSE, NULL, NULL, registration_ranges, proponent_types
                 FROM registration_field_configuration WHERE id = :first",
                [
                    'id' => $id,
                    'first' => $first['id'],
                    'title' => i::__('O festejo conta ou já contou com fomento público?'),
                    'options' => json_encode(['Sim', 'Não'], JSON_UNESCAPED_UNICODE),
                    'order' => $order,
                ]
            );

            foreach ($sources as $source) {
                $conn->executeStatement(
                    "UPDATE registration_field_configuration SET conditional = TRUE, conditional_field = :field, conditional_value = 'Sim' WHERE id = :id",
                    ['id' => $source['id'], 'field' => "field_{$id}"]
                );
            }
        });
    },

    // A pergunta "A instituição é Ponto de Cultura?" sai da pessoa jurídica com fins lucrativos e do órgão público.
    // Sem a oportunidade dos festejos, fica pendente.
    'mdc: tira a pergunta do Ponto de Cultura da pessoa jurídica com fins lucrativos e do órgão público' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $key = Services\FestivityPublication::EVENT_KEY;
        App::i()->conn->executeStatement(
            "DELETE FROM registration_field_configuration p
             USING registration_field_configuration t
             WHERE p.opportunity_id = :id AND t.opportunity_id = :id AND p.conditional_field = 'field_' || t.id
               AND p.config::jsonb ->> :key = :point AND t.config::jsonb ->> :key = :producer
               AND p.conditional_value IN ('Pessoa Jurídica com fins lucrativos', 'Órgão Público')",
            [
                'id' => $opportunity->id,
                'key' => $key,
                'point' => Services\FestivityFields::INSTITUTION_IS_POINT,
                'producer' => Services\FestivityFields::PRODUCER,
            ]
        );
    },

    // As perguntas e os anexos da etapa dos marcadores sociais do festejo passam, na mesma ordem, para o fim da etapa
    // Sobre o Realizador, e a etapa vazia sai. Sem a oportunidade dos festejos, fica pendente.
    'mdc: leva os marcadores sociais do festejo para o fim da etapa Sobre o Realizador' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $params = ['id' => $opportunity->id];
        $producer = $conn->fetchOne(
            'SELECT step_id FROM registration_field_configuration WHERE opportunity_id = :id AND config::jsonb ->> :key = :producer LIMIT 1',
            [...$params, 'key' => Services\FestivityPublication::EVENT_KEY, 'producer' => Services\FestivityFields::PRODUCER]
        );
        $markers = $conn->fetchOne(
            "SELECT step_id FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = 'agent-owner-field' AND config::jsonb ->> 'entityField' = 'raca' LIMIT 1",
            $params
        );

        if (!$producer || !$markers) {
            $app->log->warning('mdc: etapa do realizador ou dos marcadores sociais do festejo não achada');
            return;
        }

        if ($producer === $markers) {
            return;
        }

        $items = "SELECT display_order FROM registration_field_configuration WHERE step_id = :step
                  UNION ALL SELECT display_order FROM registration_file_configuration WHERE step_id = :step";
        $last = $conn->fetchOne("SELECT max(display_order) FROM ({$items}) AS i", ['step' => $producer]);
        $first = $conn->fetchOne("SELECT min(display_order) FROM ({$items}) AS i", ['step' => $markers]);
        $orders = $conn->fetchAllKeyValue('SELECT id, display_order FROM registration_step WHERE id IN (:producer, :markers)', ['producer' => $producer, 'markers' => $markers]);

        if ((int) $orders[$markers] !== (int) $orders[$producer] + 1 || ($last !== null && $first !== null && (int) $first <= (int) $last)) {
            $app->log->warning('mdc: marcadores sociais do festejo fora da posição logo depois do realizador; etapas mantidas');
            return;
        }

        $conn->transactional(function () use ($conn, $opportunity, $producer, $markers, $orders) {
            foreach (['registration_field_configuration', 'registration_file_configuration'] as $table) {
                $conn->executeStatement("UPDATE {$table} SET step_id = :producer WHERE step_id = :markers", ['producer' => $producer, 'markers' => $markers]);
            }

            $conn->executeStatement('DELETE FROM registration_step WHERE id = :markers', ['markers' => $markers]);
            $conn->executeStatement(
                'UPDATE registration_step SET display_order = display_order - 1 WHERE opportunity_id = :id AND display_order > :order',
                ['id' => $opportunity->id, 'order' => $orders[$markers]]
            );
        });
    },

    // O festejo pede, no fim de Quem realiza, o comprovante de que a pessoa ou a instituição é responsável por ele:
    // obrigatório, em PDF ou imagem e visto pela comissão. Sem a oportunidade dos festejos, fica pendente.
    'mdc: pede no festejo o comprovante de que a pessoa ou a instituição é responsável por ele' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $params = ['id' => $opportunity->id];
        $title = i::__(Services\RecognitionStep::RESPONSIBLE_PROOF);

        if ($conn->fetchOne('SELECT 1 FROM registration_file_configuration WHERE opportunity_id = :id AND trim(title) = :title', [...$params, 'title' => $title])) {
            return;
        }

        $producer = $conn->fetchAssociative(
            'SELECT id, step_id, display_order FROM registration_field_configuration WHERE opportunity_id = :id AND config::jsonb ->> :key = :producer LIMIT 1',
            [...$params, 'key' => Services\FestivityPublication::EVENT_KEY, 'producer' => Services\FestivityFields::PRODUCER]
        );

        if (!$producer) {
            $app->log->warning('mdc: tipo de realizador do festejo não achado; comprovante do responsável não criado');
            return;
        }

        // Logo antes do primeiro cartão depois do tipo de realizador ou, sem ele, no fim da etapa.
        $order = $conn->fetchOne(
            "SELECT min(display_order) FROM registration_field_configuration WHERE step_id = :step AND field_type = 'section' AND display_order > :order",
            ['step' => $producer['step_id'], 'order' => $producer['display_order']]
        ) ?? ((int) $conn->fetchOne(
            'SELECT max(display_order) FROM (SELECT display_order FROM registration_field_configuration WHERE step_id = :step
             UNION ALL SELECT display_order FROM registration_file_configuration WHERE step_id = :step) AS i',
            ['step' => $producer['step_id']]
        ) + 1);

        $conn->transactional(function () use ($conn, $opportunity, $producer, $order, $title) {
            $shift = ['opportunity' => $opportunity->id, 'order' => $order];
            $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $shift);
            $conn->executeStatement('UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $shift);

            $id = (int) $conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
            $conn->executeStatement(
                "INSERT INTO registration_file_configuration
                    (id, opportunity_id, step_id, title, description, required, categories, display_order, conditional,
                     conditional_field, conditional_value, registration_ranges, proponent_types, allowed_file_types)
                 SELECT :id, opportunity_id, step_id, :title, :description, TRUE, categories, :order, FALSE,
                     NULL, NULL, registration_ranges, proponent_types, :types
                 FROM registration_field_configuration WHERE id = :producer",
                [
                    'id' => $id,
                    'producer' => $producer['id'],
                    'title' => $title,
                    'description' => i::__('Envie um documento que comprove que a pessoa ou a instituição é responsável pelo festejo, em PDF ou imagem (JPG ou PNG).'),
                    'order' => $order,
                    'types' => json_encode(['application/pdf', 'image/jpeg', 'image/png']),
                ]
            );

            $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
            $visible["rfc_{$id}"] = 'true';
            $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                'id' => $opportunity->id,
                'fields' => json_encode($visible, JSON_UNESCAPED_UNICODE),
            ]);
        });
    },

    // Quem não localiza o ID do prêmio do Ministério da Cultura envia o comprovante da premiação, logo depois da caixa
    // "Não localizei o meu ID": obrigatório e visto pela comissão. Sem a oportunidade das mestras, fica pendente.
    'mdc: pede o comprovante da premiação do Ministério da Cultura a quem não localizou o ID' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $missing = $conn->fetchAssociative(
            "SELECT id, display_order FROM registration_field_configuration WHERE opportunity_id = :id AND config::jsonb ->> 'mdcRole' = :role LIMIT 1",
            ['id' => $opportunity->id, 'role' => Services\PrizeId::ROLE_NOT_FOUND]
        );

        if (!$missing) {
            $app->log->warning('mdc: caixa "Não localizei o meu ID" não achada; comprovante da premiação não criado');
            return;
        }

        if ($conn->fetchOne('SELECT 1 FROM registration_file_configuration WHERE opportunity_id = :id AND conditional_field = :field', ['id' => $opportunity->id, 'field' => "field_{$missing['id']}"])) {
            return;
        }

        $conn->transactional(function () use ($conn, $opportunity, $missing) {
            $order = (int) $missing['display_order'] + 1;
            $shift = ['opportunity' => $opportunity->id, 'order' => $order];
            $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $shift);
            $conn->executeStatement('UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', $shift);

            $id = (int) $conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
            $conn->executeStatement(
                "INSERT INTO registration_file_configuration
                    (id, opportunity_id, step_id, title, description, required, categories, display_order, conditional,
                     conditional_field, conditional_value, registration_ranges, proponent_types, allowed_file_types)
                 SELECT :id, opportunity_id, step_id, :title, :description, TRUE, categories, :order, TRUE,
                     :field, '1', registration_ranges, proponent_types, :types
                 FROM registration_field_configuration WHERE id = :missing",
                [
                    'id' => $id,
                    'missing' => $missing['id'],
                    'title' => i::__('Comprovação premiação'),
                    'description' => i::__('(ex.: certificado ou resultado publicado do edital)'),
                    'order' => $order,
                    'field' => "field_{$missing['id']}",
                    'types' => json_encode(['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'image/jpeg', 'image/png']),
                ]
            );

            $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
            $visible["rfc_{$id}"] = 'true';
            $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                'id' => $opportunity->id,
                'fields' => json_encode($visible, JSON_UNESCAPED_UNICODE),
            ]);
        });
    },

    'mdc: fecha os campos reabertos que ficaram nos cadastros aprovados das mestras' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        // A atualização aberta tem a versão aprovada guardada e fica aberta.
        App::i()->conn->executeStatement(
            "UPDATE registration SET editable_fields = '[]', editable_until = now()
             WHERE opportunity_id = :opportunity AND status = :approved
               AND COALESCE(editable_fields::text, '[]') NOT IN ('[]', '{}', 'null', '\"\"')
               AND NOT EXISTS (SELECT 1 FROM registration_meta v WHERE v.object_id = registration.id AND v.key = :version)",
            [
                'opportunity' => $opportunity->id,
                'approved' => Registration::STATUS_APPROVED,
                'version' => Services\ApprovedVersion::MASTER,
            ]
        );
    },

    // Guarda a versão aprovada das mestras aprovadas sem versão, com a data do último parecer.
    'mdc: guarda a versão aprovada das mestras já aprovadas' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $ids = $app->conn->fetchFirstColumn(
            'SELECT r.id FROM registration r
              WHERE r.opportunity_id = :opportunity AND r.status = :approved
                AND NOT EXISTS (SELECT 1 FROM registration_meta v WHERE v.object_id = r.id AND v.key = :version)',
            [
                'opportunity' => $opportunity->id,
                'approved' => Registration::STATUS_APPROVED,
                'version' => Services\ApprovedVersion::MASTER,
            ]
        );
        $opportunity->registerRegistrationMetadata();
        $app->disableAccessControl();

        try {
            foreach (array_map('intval', $ids) as $index => $id) {
                if ($index > 0 && $index % 50 === 0) {
                    $app->em->clear();
                }

                $registration = $app->repo('Registration')->find($id);
                Services\ApprovedVersion::store($id, Services\ApprovedVersion::MASTER, [
                    'evaluatedAt' => Services\ApprovedVersion::evaluatedAt($id),
                ] + Services\ApprovedVersion::answersAndFiles($registration) + ['updatedAt' => null]);
            }
        } finally {
            $app->enableAccessControl();
        }
    },

    // Troca a árvore de atuação v1 pela v2 (data/atuacao-v1-para-v2.json): cada item da v1 fica com o id no lugar e
    // com o nome novos, junta-se a outro (equivalência) ou é desativado; os que faltam são criados. Só age sobre a
    // v1; com a v2 já no banco, não faz nada; em outro estado, para sem mudar nada. Guarda a v1 em mdc_tree_node_v1 e
    // mdc_tree_equivalence_v1.
    'mdc: troca a árvore de atuação v1 pela v2' => function () {
        $conn = App::i()->em->getConnection();
        $plan = json_decode(file_get_contents(__DIR__ . '/data/atuacao-v1-para-v2.json'), true, flags: JSON_THROW_ON_ERROR);
        $key = fn (array $path) => implode("\x1F", $path);

        // Caminho => id dos itens ativos da árvore de atuação, só os que têm todos os pais ativos.
        $activePaths = function () use ($conn, $key): array {
            $rows = array_column($conn->fetchAllAssociative(
                "SELECT id, parent_id, name, status FROM mdc_tree_node WHERE tree = 'atuacao'"
            ), null, 'id');
            $paths = [];

            foreach ($rows as $id => $row) {
                $names = [];

                for ($current = $row; $current; $current = $rows[$current['parent_id']] ?? null) {
                    if ((int) $current['status'] <= 0 || count($names) > 4) {
                        continue 2;
                    }

                    array_unshift($names, $current['name']);

                    if ($current['parent_id'] === null) {
                        $paths[$key($names)] = (int) $id;
                        continue 2;
                    }
                }
            }

            return $paths;
        };

        $active = $activePaths();
        $missing = array_values(array_filter($plan['antes'], fn ($path) => !isset($active[$key($path)])));

        if ($missing) {
            $newMissing = array_filter($plan['itens'], fn ($item) => !isset($active[$key($item['para'])]));

            if (!$newMissing) {
                return;
            }

            App::i()->log->error(sprintf(
                'MDC: troca da árvore de atuação parada, sem mudanças: %d caminhos da v1 não estão ativos, por exemplo "%s".',
                count($missing),
                implode(' › ', $missing[0])
            ));

            return false;
        }

        $conn->beginTransaction();

        try {
            $conn->executeStatement(
                "CREATE TABLE mdc_tree_node_v1 AS
                 SELECT id, parent_id, name, level, display_order, status FROM mdc_tree_node WHERE tree = 'atuacao'"
            );
            $conn->executeStatement('CREATE TABLE mdc_tree_equivalence_v1 AS SELECT * FROM mdc_tree_equivalence');

            $october = array_flip(array_map($key, $plan['antes']));
            $reused = [];

            foreach ($plan['itens'] as $item) {
                $target = $key($item['para']);

                if ($item['de'] !== null) {
                    $reused[$target] = $active[$key($item['de'])];
                } elseif (isset($active[$target]) && !isset($october[$target])) {
                    // Item que a curadoria já criou no caminho novo: segue com ele.
                    $reused[$target] = $active[$target];
                }
            }

            $leaving = array_map(fn ($path) => $active[$key($path)], [...array_column($plan['juntar'], 'de'), ...$plan['desativar']]);
            $ids = fn (array $list) => implode(',', array_map('intval', $list)) ?: '0';

            // Sai só o item; os filhos dele têm destino próprio.
            $conn->executeStatement('UPDATE mdc_tree_node SET status = -9 WHERE id IN (' . $ids($leaving) . ')');
            // Nome provisório, para os irmãos não colidirem no meio da troca.
            $conn->executeStatement("UPDATE mdc_tree_node SET name = '__troca_' || id WHERE id IN (" . $ids($reused) . ')');

            $idOf = [];
            $order = [];

            // Os itens vêm na ordem da árvore: o pai antes dos filhos.
            foreach ($plan['itens'] as $item) {
                $path = $item['para'];
                $parentKey = count($path) > 1 ? $key(array_slice($path, 0, -1)) : null;
                $values = [
                    'parent_id' => $parentKey === null ? null : $idOf[$parentKey],
                    'name' => end($path),
                    'level' => count($path),
                    'display_order' => $order[$parentKey ?? ''] = ($order[$parentKey ?? ''] ?? 0) + 1,
                    'status' => 1,
                ];

                if (isset($reused[$key($path)])) {
                    $conn->update('mdc_tree_node', $values, ['id' => $reused[$key($path)]]);
                    $idOf[$key($path)] = $reused[$key($path)];
                } else {
                    $idOf[$key($path)] = (int) $conn->fetchOne(
                        'INSERT INTO mdc_tree_node (parent_id, name, level, display_order, status, tree) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
                        [...array_values($values), 'atuacao']
                    );
                }
            }

            // Item da curadoria abaixo de um que saiu sai junto.
            do {
                $hidden = $conn->executeStatement(
                    "UPDATE mdc_tree_node c SET status = -9 FROM mdc_tree_node p
                      WHERE c.parent_id = p.id AND c.tree = 'atuacao' AND c.status > 0 AND p.status <= 0"
                );
            } while ($hidden > 0);

            $conn->executeStatement(
                "WITH RECURSIVE t AS (
                    SELECT id, 1 AS depth FROM mdc_tree_node WHERE parent_id IS NULL AND tree = 'atuacao'
                    UNION ALL
                    SELECT c.id, t.depth + 1 FROM mdc_tree_node c JOIN t ON c.parent_id = t.id
                 )
                 UPDATE mdc_tree_node n SET level = t.depth FROM t WHERE n.id = t.id AND n.level <> t.depth"
            );

            $equivalent = array_map('intval', $conn->fetchAllKeyValue('SELECT node_id, equivalent_to FROM mdc_tree_equivalence'));

            foreach ($plan['juntar'] as $merge) {
                $node = $active[$key($merge['de'])];
                $reference = $idOf[$key($merge['para'])];

                if (!isset($equivalent[$node]) && !isset($equivalent[$reference]) && !in_array($node, $equivalent, true)) {
                    $conn->insert('mdc_tree_equivalence', ['node_id' => $node, 'equivalent_to' => $reference]);
                    $equivalent[$node] = $reference;
                }
            }

            // Confere antes de gravar: a árvore nova inteira ativa, até o nível 4, e nada fora dela além da curadoria.
            $after = $activePaths();
            $absent = array_filter($plan['itens'], fn ($item) => ($after[$key($item['para'])] ?? null) !== $idOf[$key($item['para'])]);
            $extra = array_diff_key($after, $idOf);
            $curated = array_diff(array_values($extra), array_values($active));
            $tooDeep = (int) $conn->fetchOne("SELECT COUNT(*) FROM mdc_tree_node WHERE tree = 'atuacao' AND status > 0 AND level > 4");

            if ($absent || $curated || array_intersect(array_values($extra), array_values(array_intersect_key($active, $october))) || $tooDeep) {
                throw new \RuntimeException(sprintf('conferência falhou: %d da árvore nova fora do lugar, %d itens novos fora dela, %d além do nível 4', count($absent), count($curated), $tooDeep));
            }

            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            App::i()->log->error('MDC: troca da árvore de atuação desfeita, sem mudanças: ' . $e->getMessage());

            return false;
        }
    },

    // Recalcula pela árvore v2 a atuação copiada no agente das mestras aprovadas (atividades do cartão e itens do filtro
    // da busca da Rede). Só depois da troca: sem ela registrada, espera a próxima subida.
    'mdc: recalcula a atuação das mestras aprovadas na árvore v2' => function () {
        if (!App::i()->conn->fetchOne('SELECT 1 FROM db_update WHERE name = ?', ['mdc: troca a árvore de atuação v1 pela v2'])) {
            return false;
        }

        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        (new Services\MasterPublicData)->refreshActing($opportunity);
    },

    // As cópias das mestras no ar e dos festejos publicados, lidas na árvore atual de cada uma, num job do subsite dos
    // Mestres; sem o subsite, fica pendente.
    'mdc: recalcula as cópias das mestras e dos festejos pela árvore atual' => function () {
        return RefreshTreeCopies::queueAll();
    },

    // Pergunta de gênero das mestras e dos festejos com o valor da lista do agente, nas respostas e nas cópias do agente.
    // Sem as duas oportunidades ou sem a pergunta, fica pendente.
    'mdc: grava o gênero da lista do agente nas inscrições das mestras e dos festejos' => function () {
        $masters = (new Services\FixedOpportunity)->get();
        $festivity = (new Services\FestivityOpportunity)->get();

        if (!$masters || !$festivity) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $options = json_encode([
            'Mulher cisgênero:Mulher cisgênera',
            'Homem cisgênero',
            'Mulher trans:Mulher transgênera',
            'Homem trans:Homem transgênero',
            'Não binário:Pessoa não binária',
            'Travesti',
            'Prefiro não declarar:Não desejo informar',
            'Outro',
        ], JSON_UNESCAPED_UNICODE);
        $values = [
            'Feminina' => 'Mulher cisgênero',
            'Masculina' => 'Homem cisgênero',
            'Mulher transgênera' => 'Mulher trans',
            'Homem transgênero' => 'Homem trans',
            'Não binárie' => 'Não binário',
        ];

        foreach ([$masters, $festivity] as $opportunity) {
            $row = $conn->fetchAssociative(
                "SELECT id, field_options FROM registration_field_configuration
                  WHERE opportunity_id = :id AND field_type = 'agent-owner-field' AND config::jsonb ->> 'entityField' = 'genero'
                  ORDER BY id LIMIT 1",
                ['id' => $opportunity->id]
            );

            if (!$row) {
                $app->log->warning("mdc: pergunta de gênero não achada na oportunidade {$opportunity->id}");

                return false;
            }

            $field = $row['id'];
            // As opções mudam só quando têm um valor fora da lista do agente.
            $current = array_map(fn ($option) => explode(':', (string) $option, 2)[0], json_decode((string) $row['field_options'], true) ?: []);
            $outdated = (bool) array_intersect($current, array_keys($values));

            $conn->transactional(function () use ($conn, $opportunity, $field, $options, $values, $outdated) {
                if ($outdated) {
                    $conn->executeStatement('UPDATE registration_field_configuration SET field_options = :options WHERE id = :id', ['options' => $options, 'id' => $field]);
                }

                foreach ($values as $old => $new) {
                    $params = ['opportunity' => $opportunity->id, 'old' => $old, 'new' => $new];

                    $conn->executeStatement(
                        'UPDATE registration_meta m SET value = :new FROM registration r
                          WHERE r.id = m.object_id AND r.opportunity_id = :opportunity AND m.key = :key AND m.value = :old',
                        [...$params, 'key' => "field_{$field}"]
                    );
                    $conn->executeStatement(
                        "UPDATE registration SET agents_data = jsonb_set(agents_data::jsonb, '{owner,genero}', to_jsonb(CAST(:new AS text)))::text
                          WHERE opportunity_id = :opportunity
                            AND CASE WHEN agents_data ~ '^\s*\{' THEN agents_data::jsonb #>> '{owner,genero}' END = :old",
                        $params
                    );
                }
            });
        }
    },

    // A comissão das mestras vê a data da titulação do notório saber. Sem a oportunidade ou a pergunta, fica pendente.
    'mdc: mostra à comissão a data da titulação do notório saber' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $field = $conn->fetchOne(
            "SELECT id FROM registration_field_configuration WHERE opportunity_id = :id AND config::jsonb ->> :mark = 'knowledgeDate' LIMIT 1",
            ['id' => $opportunity->id, 'mark' => Services\MasterPortfolio::MARK]
        );

        if (!$field) {
            $app->log->warning("mdc: data da titulação não achada na oportunidade {$opportunity->id}");
            return false;
        }

        $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];

        if (($visible["field_{$field}"] ?? null) !== 'true') {
            $visible["field_{$field}"] = 'true';
            $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                'id' => $opportunity->id,
                'fields' => json_encode($visible, JSON_UNESCAPED_UNICODE),
            ]);
        }
    },

    // Nas inscrições já moderadas das mestras e dos festejos, o histórico da moderação começa com o último reenvio e a
    // aprovação lidos da inscrição. Sem as duas oportunidades, fica pendente.
    'mdc: grava o histórico da moderação das inscrições já moderadas' => function () {
        $programs = [
            Services\ApprovedVersion::MASTER => (new Services\FixedOpportunity)->get(),
            Services\ApprovedVersion::FESTIVITY => (new Services\FestivityOpportunity)->get(),
        ];

        foreach (array_filter($programs) as $version => $opportunity) {
            App::i()->conn->executeStatement(
                "INSERT INTO registration_meta (id, object_id, key, value)
                 SELECT nextval('registration_meta_id_seq'), id, :history, steps::text FROM (
                     SELECT r.id, (
                         SELECT jsonb_agg(step ORDER BY step ->> 'at', step ->> 'step' = CAST(:step_approved AS text)) FROM (
                             SELECT jsonb_build_object(
                                 'step', CASE WHEN r.status = :approved AND r.edit_sent_timestamp::text > coalesce(v.value::jsonb ->> 'evaluatedAt', '')
                                              THEN CAST(:updated AS text) ELSE CAST(:resent AS text) END,
                                 'at', r.edit_sent_timestamp::text
                             ) AS step WHERE r.edit_sent_timestamp IS NOT NULL
                             UNION ALL
                             SELECT jsonb_build_object('step', CAST(:step_approved AS text), 'at', v.value::jsonb ->> 'evaluatedAt')
                              WHERE r.status = :approved AND v.value::jsonb ->> 'evaluatedAt' IS NOT NULL
                         ) found
                     ) AS steps
                       FROM registration r
                       LEFT JOIN registration_meta v ON v.object_id = r.id AND v.key = :version
                      WHERE r.opportunity_id = :opportunity AND r.status > 0
                        AND NOT EXISTS (SELECT 1 FROM registration_meta h WHERE h.object_id = r.id AND h.key = :history)
                 ) history WHERE steps IS NOT NULL",
                [
                    'history' => Services\Moderation::HISTORY,
                    'version' => $version,
                    'opportunity' => $opportunity->id,
                    'approved' => Registration::STATUS_APPROVED,
                    'updated' => Services\Moderation::STEP_UPDATED,
                    'resent' => Services\Moderation::STEP_RESENT,
                    'step_approved' => Services\Moderation::STEP_APPROVED,
                ]
            );
        }

        if (count(array_filter($programs)) < count($programs)) {
            return false;
        }
    },

    // A pergunta das Mestras e Mestres do festejo é opcional e a nota não pede mínimo; nota trocada à mão fica.
    // Sem a oportunidade dos festejos, fica pendente.
    'mdc: deixa opcional a pergunta das Mestras e Mestres do festejo' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $params = ['id' => $opportunity->id, 'type' => Services\FestivityMastersField::SLUG];
        $conn = App::i()->conn;

        $conn->executeStatement('UPDATE registration_field_configuration SET required = false WHERE opportunity_id = :id AND field_type = :type', $params);
        $conn->executeStatement(
            'UPDATE registration_field_configuration SET description = :new WHERE opportunity_id = :id AND field_type = :type AND description = :old',
            $params + [
                'old' => 'Indique pelo menos uma Mestra ou um Mestre da Rede Nacional que participe do Festejo. Busque pelo nome. Se a Mestra ou Mestre não tiver cadastro na Rede, você poderá citá-la(lo) no campo “Sobre”.',
                'new' => i::__('Indique as Mestras e os Mestres da Rede Nacional que participam do Festejo. Busque pelo nome. Se a Mestra ou o Mestre não tiver cadastro na Rede, você poderá citá-la(lo) no campo “Sobre”.'),
            ]
        );
    },

    // Põe as fotos, o vídeo e os links depois da foto principal, abertos à comissão, e deixa um portfólio só, sem os
    // outros anexos. Sem a oportunidade, a foto principal ou o portfólio, fica pendente.
    'mdc: põe no festejo as fotos, o vídeo e os links e deixa um portfólio só' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $files = $conn->fetchAllAssociativeIndexed(
            'SELECT id, display_order, title FROM registration_file_configuration WHERE opportunity_id = :id ORDER BY display_order, id',
            ['id' => $opportunity->id]
        );
        $mark = (array) json_decode((string) $conn->fetchOne(
            'SELECT value FROM opportunity_meta WHERE object_id = :id AND key = :key',
            ['id' => $opportunity->id, 'key' => Services\FestivityFiles::MARK]
        ), true);
        $marked = fn (string $group) => array_values(array_filter(array_keys($files), fn ($id) => ($mark["rfc_{$id}"] ?? null) === $group));
        $photo = $marked(Services\FestivityFiles::PHOTO_GROUP)[0] ?? null;
        [$portfolio, $others] = [$marked('downloads')[0] ?? null, array_slice($marked('downloads'), 1)];

        if (!$photo || !$portfolio) {
            $app->log->warning('mdc: foto principal ou portfólio do festejo não achados');
            return false;
        }

        $conn->transactional(function () use ($conn, $opportunity, $files, $mark, $photo, $portfolio, $others) {
            $photos = $conn->fetchOne(
                'SELECT id FROM registration_field_configuration WHERE opportunity_id = :id AND field_type = :type',
                ['id' => $opportunity->id, 'type' => Services\FestivityPhotosField::SLUG]
            );

            if (!$photos) {
                // Entram logo depois da foto principal; o que vem depois desce três posições.
                $order = (int) $files[$photo]['display_order'];
                $params = ['opportunity' => $opportunity->id, 'order' => $order + 1];
                $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 3 WHERE opportunity_id = :opportunity AND display_order >= :order', $params);
                $conn->executeStatement('UPDATE registration_file_configuration SET display_order = display_order + 3 WHERE opportunity_id = :opportunity AND display_order >= :order', $params);

                $insert = function (string $type, string $title, string $description, array $config, int $order) use ($conn, $photo): int {
                    $id = (int) $conn->fetchOne("SELECT nextval('registration_field_configuration_id_seq')");
                    $conn->executeStatement(
                        "INSERT INTO registration_field_configuration
                            (id, opportunity_id, step_id, title, description, categories, required, field_type, field_options, max_size,
                             display_order, config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types)
                         SELECT :id, opportunity_id, step_id, :title, :description, categories, FALSE, :type, '[]', NULL,
                             :order, :config, FALSE, NULL, NULL, registration_ranges, proponent_types
                         FROM registration_file_configuration WHERE id = :photo",
                        [
                            'id' => $id,
                            'photo' => $photo,
                            'type' => $type,
                            'title' => $title,
                            'description' => $description,
                            'config' => json_encode((object) $config),
                            'order' => $order,
                        ]
                    );

                    return $id;
                };

                $photos = $insert(
                    Services\FestivityPhotosField::SLUG,
                    i::__('Fotos do festejo'),
                    sprintf(i::__('Até %d fotos das festas e das atividades do festejo, em JPG ou PNG.'), Services\FestivityPhotosField::MAX),
                    [],
                    $order + 1
                );
                $video = $insert(
                    'url',
                    i::__('Coloque aqui um vídeo contando a história do festejo'),
                    i::__('Link do YouTube ou do Vimeo.'),
                    ['mdcRole' => Services\FestivityFields::VIDEO_ROLE],
                    $order + 2
                );
                $links = $insert(
                    'links',
                    i::__('Coloque aqui demais links para vídeos, matérias e informações do festejo'),
                    i::__('Os links do YouTube e do Vimeo aparecem como vídeo na página do festejo.'),
                    ['title' => 'true'],
                    $order + 3
                );

                $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
                $visible["field_{$photos}"] = 'true';
                $visible["field_{$video}"] = 'true';
                $visible["field_{$links}"] = 'true';
                $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                    'id' => $opportunity->id,
                    'fields' => json_encode($visible, JSON_UNESCAPED_UNICODE),
                ]);
            }

            if (trim((string) $files[$portfolio]['title']) === 'Portfólio do festejo (arquivo 1)') {
                $conn->executeStatement(
                    'UPDATE registration_file_configuration SET title = :title WHERE id = :id',
                    ['id' => $portfolio, 'title' => i::__('Portfólio do festejo')]
                );
            }

            if (!$others) {
                return;
            }

            // Os outros anexos saem do formulário, da comissão e da marca, como o anexo apagado na configuração.
            $conn->executeStatement(
                'DELETE FROM file WHERE object_type = :type AND object_id IN (:ids)',
                ['type' => \MapasCulturais\Entities\RegistrationFileConfiguration::class, 'ids' => $others],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );
            $conn->executeStatement(
                'DELETE FROM registration_file_configuration WHERE id IN (:ids)',
                ['ids' => $others],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );

            $retired = array_map(fn ($id) => "rfc_{$id}", $others);
            $visible = json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
            $conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
                'id' => $opportunity->id,
                'fields' => json_encode(array_diff_key($visible, array_flip($retired)), JSON_UNESCAPED_UNICODE),
            ]);
            $conn->executeStatement('UPDATE opportunity_meta SET value = :value WHERE object_id = :id AND key = :key', [
                'id' => $opportunity->id,
                'key' => Services\FestivityFiles::MARK,
                'value' => json_encode((object) array_diff_key($mark, array_flip($retired))),
            ]);
        });
    },

    // Nas fases das Mestras e Mestres, o status 3 se chama "Recusado"; a regra de um cadastro por pessoa e o selo do
    // programa ficam só com o plugin. Sem a oportunidade, fica pendente.
    'mdc: nomeia o cadastro recusado e deixa com o plugin o limite e o selo das Mestras e Mestres' => function () {
        if (!$opportunity = (new Services\FixedOpportunity)->get()) {
            return false;
        }

        App::i()->conn->executeStatement(
            "UPDATE opportunity_meta m SET value = (m.value::jsonb || jsonb_build_object('3', CAST(:label AS text)))::text FROM opportunity o
             WHERE o.id = m.object_id AND (o.id = :id OR o.parent_id = :id) AND m.key = 'statusLabels' AND m.value::jsonb -> '3' IS NULL",
            ['id' => $opportunity->id, 'label' => i::__('Recusado')]
        );
        App::i()->conn->executeStatement(
            "DELETE FROM opportunity_meta WHERE key IN ('registrationLimitPerOwner', 'proponentSeals', 'categorySeals')
             AND object_id IN (SELECT id FROM opportunity WHERE id = :id OR parent_id = :id)",
            ['id' => $opportunity->id]
        );
    },

    // Nas fases dos festejos, o status 3 se chama "Recusado". Sem a oportunidade, fica pendente.
    'mdc: nomeia o festejo recusado' => function () {
        if (!$opportunity = (new Services\FestivityOpportunity)->get()) {
            return false;
        }

        App::i()->conn->executeStatement(
            "UPDATE opportunity_meta m SET value = (m.value::jsonb || jsonb_build_object('3', CAST(:label AS text)))::text FROM opportunity o
             WHERE o.id = m.object_id AND (o.id = :id OR o.parent_id = :id) AND m.key = 'statusLabels' AND m.value::jsonb -> '3' IS NULL",
            ['id' => $opportunity->id, 'label' => i::__('Recusado')]
        );
    },

    // Fecha as alterações de cadastro aprovado abertas sem a marca da alteração. Sem o programa, fica pendente.
    'mdc: fecha as alterações abertas antes da marca da alteração' => function () {
        if (!$ids = (new Services\ProgramOpportunities)->ids()) {
            return false;
        }

        App::i()->conn->executeStatement(
            "UPDATE registration SET editable_fields = '[]', editable_until = now()
             WHERE opportunity_id IN (:ids) AND status = :approved
               AND COALESCE(editable_fields::text, '[]') NOT IN ('[]', '{}', 'null', '\"\"')
               AND NOT EXISTS (SELECT 1 FROM registration_meta m WHERE m.object_id = registration.id AND m.key = :mark)",
            ['ids' => $ids, 'approved' => Registration::STATUS_APPROVED, 'mark' => Services\ApprovedUpdate::MARK],
            ['ids' => ArrayParameterType::INTEGER]
        );
    },

    'mdc: descarta as alterações em andamento sem a guarda do cadastro aprovado' => function () {
        if (!$ids = (new Services\ProgramOpportunities)->ids()) {
            return false;
        }

        $conn = App::i()->conn;
        $params = ['ids' => $ids, 'approved' => Registration::STATUS_APPROVED, 'mark' => Services\ApprovedUpdate::MARK, 'kept' => Services\ApprovedUpdateCopy::META];
        $where = "r.opportunity_id IN (:ids) AND r.status = :approved
               AND (SELECT m.value::jsonb ->> 'situacao' FROM registration_meta m WHERE m.object_id = r.id AND m.key = :mark) IN ('aberta', 'enviada')
               AND NOT EXISTS (SELECT 1 FROM registration_meta k WHERE k.object_id = r.id AND k.key = :kept)";
        $found = $conn->fetchFirstColumn("SELECT r.id FROM registration r WHERE {$where}", $params, ['ids' => ArrayParameterType::INTEGER]);

        if (!$found) {
            return;
        }

        $conn->executeStatement(
            "UPDATE registration SET editable_fields = '[]', editable_until = now() WHERE id IN (:found)",
            ['found' => $found],
            ['found' => ArrayParameterType::INTEGER]
        );
        $conn->executeStatement(
            "UPDATE registration_meta SET value = (value::jsonb || jsonb_build_object('situacao', :discarded::text, 'concluidaEm', :now::text))::text
             WHERE key = :mark AND object_id IN (:found)",
            ['found' => $found, 'mark' => Services\ApprovedUpdate::MARK, 'discarded' => Services\ApprovedUpdate::MARK_DISCARDED, 'now' => date(DATE_ATOM)],
            ['found' => ArrayParameterType::INTEGER]
        );
    },

    'mdc: põe o vídeo do festejo na galeria de vídeo, com título' => function () {
        App::i()->conn->executeStatement(
            "UPDATE registration_field_configuration SET field_type = :type, description = :description
             WHERE config LIKE :role",
            [
                'type' => Services\FestivityVideoField::SLUG,
                'description' => i::__('Vídeos do YouTube ou do Vimeo, com título.'),
                'role' => '%"mdcRole":"' . Services\FestivityFields::VIDEO_ROLE . '"%',
            ]
        );
    },

    // Os jobs do programa passam a rodar no subsite dos Mestres: a devolução diária é agendada de novo e os recálculos
    // pendentes mudam de subsite. Sem o subsite, fica pendente.
    'mdc: leva os jobs do programa para o subsite dos Mestres' => function () {
        if (!$subsite = Plugin::subsite()) {
            return false;
        }

        $conn = App::i()->conn;
        $conn->executeStatement('DELETE FROM job WHERE name = ?', [ReleaseStaleDrafts::SLUG]);
        ReleaseStaleDrafts::schedule();
        $conn->executeStatement('UPDATE job SET subsite_id = ? WHERE name = ? AND status = 0', [$subsite->id, RefreshTreeCopies::SLUG]);
    },

    // Os marcadores sociais das mestras e dos festejos usam a lista do perfil no padrão SNIIC. Deficiência e
    // comunidade tradicional ficam numa pergunta só, no lugar do Sim ou Não, e entra a comunidade fora da lista. Só
    // nas duas oportunidades do programa; sem uma delas, sem a lista ou sem um marcador, fica pendente.
    'mdc: põe os marcadores sociais das mestras e dos festejos na lista do perfil' => function () {
        $masters = (new Services\FixedOpportunity)->get();
        $festivity = (new Services\FestivityOpportunity)->get();

        if (!$masters || !$festivity) {
            return false;
        }

        $app = App::i();
        $conn = $app->conn;
        $markers = ['genero', 'orientacaoSexual', 'raca', 'pessoaDeficiente', 'comunidadesTradicional'];
        $standard = APPLICATION_PATH . 'plugins/SNIICDataStandard/agent-types.php';
        $definitions = is_file($standard) ? (include $standard)['metadata'] ?? [] : [];
        $options = [];

        // As opções como a configuração do campo no core monta, sem a opção vazia.
        foreach ($markers as $key) {
            $list = [];

            foreach ($definitions[$key]['options'] ?? [] as $value => $label) {
                if ((string) $value !== '') {
                    $list[] = is_string($value) && $value !== $label ? "{$value}:{$label}" : $label;
                }
            }

            if (!$list) {
                $app->log->warning("mdc: lista do padrão SNIIC do marcador social {$key} não achada");
                return false;
            }

            $options[$key] = json_encode($list, JSON_UNESCAPED_UNICODE);
        }

        $forms = [];

        foreach ([$masters, $festivity] as $opportunity) {
            $params = ['opportunity' => $opportunity->id];
            $rows = $conn->fetchAllAssociative(
                'SELECT id, display_order, field_type, title, required, conditional, conditional_field, config
                   FROM registration_field_configuration WHERE opportunity_id = :opportunity ORDER BY display_order, id',
                $params
            );
            $byId = array_column($rows, null, 'id');
            $fields = [];
            $parents = [];

            foreach ($rows as $row) {
                $config = json_decode((string) $row['config'], true);

                if ($row['field_type'] === 'agent-owner-field' && is_array($config) && is_string($config['entityField'] ?? null)) {
                    $fields[$config['entityField']] ??= $row;
                }
            }

            foreach ($markers as $key) {
                if (!isset($fields[$key])) {
                    $app->log->warning("mdc: pergunta do marcador social {$key} não achada na oportunidade {$opportunity->id}");
                    return false;
                }
            }

            // O Sim ou Não de que a deficiência e a comunidade dependem, sem condição própria e sem outra pergunta.
            foreach (['pessoaDeficiente', 'comunidadesTradicional'] as $key) {
                $field = $fields[$key];
                $match = [];
                $parent = $field['conditional'] && preg_match('/^field_(\d+)$/', (string) $field['conditional_field'], $match)
                    ? $byId[(int) $match[1]] ?? null
                    : null;

                if (!$parent || $parent['field_type'] !== 'select') {
                    continue;
                }

                $name = "field_{$parent['id']}";
                $dependents = count(array_filter($rows, fn ($row) => $row['conditional_field'] === $name))
                    + (int) $conn->fetchOne('SELECT count(*) FROM registration_file_configuration WHERE opportunity_id = :opportunity AND conditional_field = :name', [...$params, 'name' => $name]);

                if ($parent['conditional'] || $dependents !== 1) {
                    $app->log->warning("mdc: o Sim ou Não do marcador social {$key} tem condição ou outras perguntas na oportunidade {$opportunity->id}");
                    return false;
                }

                $parents[$key] = $parent;
            }

            $forms[] = [$opportunity, $fields, $parents];
        }

        $conn->transactional(function () use ($conn, $options, $forms) {
            foreach ($forms as [$opportunity, $fields, $parents]) {
                $params = ['opportunity' => $opportunity->id];

                foreach ($options as $key => $list) {
                    $conn->executeStatement(
                        'UPDATE registration_field_configuration SET field_options = :options WHERE opportunity_id = :opportunity AND id = :id',
                        [...$params, 'id' => $fields[$key]['id'], 'options' => $list]
                    );
                }

                // A pergunta do marcador fica com o título e a obrigatoriedade do Sim ou Não, que sai.
                foreach ($parents as $key => $parent) {
                    $conn->executeStatement(
                        'UPDATE registration_field_configuration
                            SET title = :title, required = :required, conditional = FALSE, conditional_field = NULL, conditional_value = NULL
                          WHERE opportunity_id = :opportunity AND id = :id',
                        [...$params, 'id' => $fields[$key]['id'], 'title' => $parent['title'], 'required' => $parent['required']],
                        ['required' => ParameterType::BOOLEAN]
                    );
                    $conn->executeStatement('DELETE FROM registration_field_configuration WHERE opportunity_id = :opportunity AND id = :id', [...$params, 'id' => $parent['id']]);
                }

                if (isset($fields['comunidadesTradicionalOutros'])) {
                    continue;
                }

                // A comunidade fora da lista entra logo depois da comunidade; o que vem depois desce uma posição.
                $community = $fields['comunidadesTradicional'];
                $order = (int) $community['display_order'] + 1;
                $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', [...$params, 'order' => $order]);
                $conn->executeStatement('UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE opportunity_id = :opportunity AND display_order >= :order', [...$params, 'order' => $order]);
                $conn->executeStatement(
                    "INSERT INTO registration_field_configuration
                        (id, opportunity_id, step_id, title, description, categories, required, field_type, field_options, max_size,
                         display_order, config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types)
                     SELECT nextval('registration_field_configuration_id_seq'), opportunity_id, step_id, :title, '', categories, FALSE,
                         'agent-owner-field', '[]', NULL, :order, :config, FALSE, NULL, NULL, registration_ranges, proponent_types
                     FROM registration_field_configuration WHERE opportunity_id = :opportunity AND id = :community",
                    [
                        ...$params,
                        'community' => $community['id'],
                        'title' => i::__('Não encontrou seu povo ou comunidade tradicional? Informe qual:'),
                        'order' => $order,
                        'config' => json_encode(['entityField' => 'comunidadesTradicionalOutros']),
                    ]
                );
            }
        });
    },
];
