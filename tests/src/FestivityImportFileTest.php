<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MDC\Services\FestivityAccessibilityField;
use MDC\Services\FestivityAgendaField;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityMastersField;
use MDC\Services\FestivityPeriodField;
use MDC\Services\FestivityPhotosField;
use MDC\Services\FestivityVideoField;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivityShelterField;
use MDC\Services\FestivityYearsField;
use MDC\Services\FixedOpportunity;
use MDC\Services\Moderation;
use MDC\Services\OwnFields;
use OpportunityExporter\Exporter;
use OpportunityExporter\Importer;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O arquivo de importação da oportunidade dos festejos (data/festejos-oportunidade.json): a marca do programa, as
 * referências inteiras, sem limite por pessoa, e a oportunidade que ele monta.
 */
class FestivityImportFileTest extends TestCase
{
    use FestivityFormFile;
    use RequestFactory;
    use UserDirector;

    /** @return string[] os marcadores de campo e de anexo do formulário (`FIELD(..)`, `FILE(..)`) */
    private function references(array $form): array
    {
        return [...array_keys($form['fields'] ?? []), ...array_keys($form['attachments'] ?? [])];
    }

    function testTheFileCarriesTheProgramMarkAndNoLimitPerPerson()
    {
        $file = $this->festivityFormFile();
        $evaluation = $file['phases'][0]['evaluationPhase'] ?? [];

        $this->assertSame('documentary', $evaluation['type'] ?? null, 'A moderação documental na raiz');
        $this->assertTrue($evaluation['mdcOpportunity']['isContinuousFlow'] ?? null, 'Com a marca do programa e o fluxo contínuo');
        $this->assertTrue($evaluation['autoApplicationAllowed'] ?? null, 'Com a autoaplicação');
        $this->assertEmpty($file['vacancyLimits']['registrationLimitPerOwner'] ?? null, 'Sem limite de inscrição por pessoa');
        $this->assertCount(6, $file['phases'][0]['form']['steps'] ?? [], 'As 6 etapas');
    }

    function testEveryVisibleFieldAndConditionPointsToTheForm()
    {
        $form = $this->festivityFormFile()['phases'][0]['form'];
        $references = $this->references($form);

        foreach (array_keys($this->festivityFormFile()['phases'][0]['evaluationPhase']['avaliableEvaluationFields'] ?? []) as $key) {
            if ($key !== 'agentsSummary') {
                $this->assertContains(ltrim($key, ':%'), $references, "O campo visível à comissão {$key} existe no arquivo");
            }
        }

        foreach ([...($form['fields'] ?? []), ...($form['attachments'] ?? [])] as $reference => $item) {
            if ($item['conditional'] ?? false) {
                $this->assertContains($item['conditionalField'] ?? null, $references, "A condição de {$reference} aponta para um campo do arquivo");
            }

            $this->assertArrayHasKey($item['step'] ?? '', $form['steps'], "{$reference} está numa etapa do arquivo");
        }
    }

    // Importa o arquivo dado (ou o do repositório) em rascunho e sem os limites de vagas, como saasSuperAdmin.
    private function importFestivity(?array $data = null): Opportunity
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;

        $opportunity = (new Importer(
            onwerEntity: $admin->profile,
            data: $data ?? $this->festivityFormFile(),
            dates: true,
            statusLabels: true,
            status: Opportunity::STATUS_DRAFT,
        ))->import();

        $this->app->em->clear();

        return $this->app->repo('Opportunity')->find($opportunity->id);
    }

    // A posição da pergunta ou do anexo na etapa dele, contada a partir de 1.
    private function position(Opportunity $opportunity, RegistrationFieldConfiguration|RegistrationFileConfiguration $item): int
    {
        $orders = array_map(
            fn ($other) => (int) $other->displayOrder,
            array_filter([...$opportunity->registrationFieldConfigurations, ...$opportunity->registrationFileConfigurations], fn ($other) => $other->step->id === $item->step->id)
        );
        sort($orders);

        return array_search((int) $item->displayOrder, $orders, true) + 1;
    }

    private function lawAttachment(Opportunity $opportunity): RegistrationFileConfiguration
    {
        $titles = ['Arquivo da lei', 'Reconhecimento legislação'];
        $found = array_filter($opportunity->registrationFileConfigurations, fn ($file) => in_array($file->title, $titles, true));
        $this->assertCount(1, $found, 'Um anexo da lei');

        return array_values($found)[0];
    }

    function testTheLawAttachmentIsAskedOnYesSeenByTheCommissionAndMarkedForTheEvent()
    {
        $opportunity = $this->importFestivity();
        $law = $this->lawAttachment($opportunity);
        $question = array_values(array_filter(
            $opportunity->registrationFieldConfigurations,
            fn ($field) => FestivityPublication::markOf($field) === FestivityFields::LAW
        ))[0];

        $this->assertSame(
            [$question->step->id, $question->displayOrder + 1, true, true, $question->fieldName, 'Sim', ['application/pdf', 'image/jpeg', 'image/png']],
            [$law->step->id, $law->displayOrder, $law->required, $law->conditional, $law->conditionalField, $law->conditionalValue, $law->allowedFileTypes],
            'Logo depois da pergunta, obrigatório no "Sim", em PDF ou imagem'
        );
        $this->assertSame('true', ((array) $opportunity->avaliableEvaluationFields)[$law->fileGroupName] ?? null, 'A comissão vê o anexo');
        $this->assertSame([$law->fileGroupName], array_keys(FestivityFiles::marked($opportunity), FestivityFields::LAW_FILE, true), 'A marca aponta para o anexo importado');

        // Marca a importada como oportunidade do programa.
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $opportunity->id;
        $exported = json_decode((new Exporter($opportunity))->export(), true);
        $reference = fn (string $prefix) => array_map(
            fn ($key) => "%{$key}",
            array_keys(array_filter($exported['phases'][0]['form']['attachments'], fn ($file) => str_starts_with($file['title'], $prefix)))
        );
        $this->assertSame(
            [
                ...array_fill_keys([...$reference('Arquivo da lei'), ...$reference('Reconhecimento legislação')], FestivityFields::LAW_FILE),
                ...array_fill_keys($reference('Foto principal'), 'avatar'),
                ...array_fill_keys($reference('Portfólio do festejo'), 'downloads'),
            ],
            $exported['phases'][0]['evaluationPhase']['mdcOpportunity']['eventFiles'] ?? [],
            'A exportação devolve a marca, pela referência de cada anexo exportado'
        );
    }

    /** @return list<RegistrationFieldConfiguration|RegistrationFileConfiguration> os itens da última etapa, em ordem */
    private function presentationStep(Opportunity $opportunity): array
    {
        $step = array_values(array_filter($opportunity->registrationSteps->toArray(), fn ($step) => $step->name === 'Apresentação e LGPD'))[0];
        $items = array_merge(
            array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->step->id === $step->id),
            array_filter($opportunity->registrationFileConfigurations, fn ($file) => $file->step->id === $step->id),
        );
        usort($items, fn ($a, $b) => $a->displayOrder <=> $b->displayOrder);

        return $items;
    }

    function testThePresentationStepTakesThePhotoTheNetworksAndThePortfolioOutOfTheCommission()
    {
        $opportunity = $this->importFestivity();
        $items = array_slice($this->presentationStep($opportunity), 1, 15);
        $files = array_values(array_filter($items, fn ($item) => $item instanceof RegistrationFileConfiguration));
        $media = array_values(array_filter($items, fn ($item) => in_array($item->fieldType ?? null, [FestivityPhotosField::SLUG, FestivityVideoField::SLUG, 'links'], true)));
        $networks = array_values(array_filter($items, fn ($item) => !$item instanceof RegistrationFileConfiguration && !in_array($item, $media, true)));

        $this->assertSame(
            ['foto', FestivityPhotosField::SLUG, FestivityVideoField::SLUG, 'links', ...FestivityFields::NETWORKS, 'portfolio'],
            array_map(fn ($item) => match (true) {
                $item instanceof RegistrationFileConfiguration => str_starts_with($item->title, 'Foto') ? 'foto' : 'portfolio',
                in_array($item, $media, true) => $item->fieldType,
                default => FestivityPublication::markOf($item),
            }, $items),
            'A foto, as fotos, o vídeo, os links, as dez redes e o portfólio, na ordem do formulário'
        );
        $this->assertSame(['text'], array_values(array_unique(array_map(fn ($field) => $field->fieldType, $networks))));
        $this->assertSame([['image/jpeg', 'image/png'], ['application/pdf', 'image/jpeg', 'image/png']], array_map(fn ($file) => $file->allowedFileTypes, $files));
        $this->assertSame([false], array_values(array_unique(array_map(fn ($item) => (bool) $item->required, $items))), 'Tudo opcional');
        $this->assertSame(
            [$files[0]->fileGroupName => 'avatar', $files[1]->fileGroupName => 'downloads'],
            array_diff_key(FestivityFiles::marked($opportunity), [$this->lawAttachment($opportunity)->fileGroupName => true]),
            'A foto vai à foto do evento e o portfólio aos arquivos'
        );

        $visible = array_keys(array_filter((array) $opportunity->avaliableEvaluationFields, fn ($value) => $value === 'true'));
        $names = array_map(fn ($item) => $item instanceof RegistrationFileConfiguration ? $item->fileGroupName : $item->fieldName, $items);
        $mediaNames = array_map(fn ($field) => $field->fieldName, $media);

        $this->assertNotContains(null, $names);
        $this->assertSame($mediaNames, array_values(array_intersect($names, $visible)), 'A comissão vê só as fotos, o vídeo e os links');
    }

    function testTheConsentClosesTheFormOutOfTheCommission()
    {
        $opportunity = $this->importFestivity();
        [$section, $consent] = array_slice($this->presentationStep($opportunity), -2);

        $this->assertSame(['section', 'Termo de Responsabilidade (LGPD)'], [$section->fieldType, $section->title]);
        $this->assertSame(
            ['checkbox', true, FestivityFields::CONSENT],
            [$consent->fieldType, $consent->required, FestivityPublication::markOf($consent)],
            'A caixa obrigatória do aceite, marcada para o evento'
        );
        $this->assertStringContainsString('depois de aprovado pela moderação', $consent->title, 'O festejo entra no Calendário depois da moderação');
        $this->assertArrayNotHasKey($consent->fieldName, (array) $opportunity->avaliableEvaluationFields, 'A comissão não vê o aceite');
    }

    function testTheUsualPeriodOpensTheLocationAndAgendaStepSeenByTheCommission()
    {
        $opportunity = $this->importFestivity();
        $period = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === FestivityPeriodField::SLUG));

        $this->assertCount(1, $period);
        $this->assertSame(['Calendário e Agenda', 2, false], [$period[0]->step->name, $this->position($opportunity, $period[0]), (bool) $period[0]->required]);
        $this->assertSame('true', ((array) $opportunity->avaliableEvaluationFields)[$period[0]->fieldName] ?? null, 'A comissão lê a resposta');
    }

    function testTheAgendaComesAfterTheUsualPeriodRequiredAndSeenByTheCommission()
    {
        $opportunity = $this->importFestivity();
        $fields = $opportunity->registrationFieldConfigurations;
        $agenda = array_values(array_filter($fields, fn ($field) => $field->fieldType === FestivityAgendaField::SLUG));
        $territory = array_values(array_filter($fields, fn ($field) => FestivityPublication::markOf($field) === FestivityFields::TERRITORY))[0];

        $this->assertCount(1, $agenda);
        $this->assertSame(['Calendário e Agenda', 3, true, false], [$agenda[0]->step->name, $this->position($opportunity, $agenda[0]), (bool) $agenda[0]->required, (bool) $agenda[0]->conditional]);
        $this->assertGreaterThan($this->position($opportunity, $agenda[0]), $this->position($opportunity, $territory), 'O território vem depois');
        $this->assertSame('true', ((array) $opportunity->avaliableEvaluationFields)[$agenda[0]->fieldName] ?? null, 'A comissão lê a agenda');
    }

    function testTheMastersComeAfterTheLawSeenByTheCommission()
    {
        $opportunity = $this->importFestivity();
        $question = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => FestivityPublication::markOf($field) === FestivityFields::WITH_MASTERS))[0];
        $masters = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === FestivityMastersField::SLUG))[0];
        $visible = (array) $opportunity->avaliableEvaluationFields;

        $this->assertSame(['Impacto Cultural, Social e Econômico', 6, false, ['Sim', 'Não']], [$question->step->name, $this->position($opportunity, $question), (bool) $question->required, $question->fieldOptions], 'Depois da lei e do anexo');
        $this->assertSame([7, false, $question->fieldName, 'Sim'], [$this->position($opportunity, $masters), (bool) $masters->required, $masters->conditionalField, $masters->conditionalValue], 'No "Sim", opcional');
        $this->assertSame(['true', 'true'], [$visible[$question->fieldName] ?? null, $visible[$masters->fieldName] ?? null], 'A comissão vê os dois');
        $this->assertSame(['mestres', 'mestres'], [$question->config[Moderation::BLOCK] ?? null, $masters->config[Moderation::BLOCK] ?? null], 'No mesmo bloco da moderação');
    }

    function testTheImportKeepsOnlyMarksOfItsAttachmentsToTheAllowedGroups()
    {
        $other = $this->lawAttachment($this->importFestivity())->fileGroupName;
        $data = $this->festivityFormFile();
        $mark = &$data['phases'][0]['evaluationPhase']['mdcOpportunity']['eventFiles'];
        $law = array_search(FestivityFields::LAW_FILE, $mark, true);
        $mark[$other] = FestivityFields::LAW_FILE;
        $mark['%FILE(zzzz)'] = FestivityFields::LAW_FILE;
        $data['phases'][0]['form']['attachments']['FILE(zzzy)'] = ['title' => 'Comprovante de organizador'] + $data['phases'][0]['form']['attachments'][ltrim($law, '%')];
        $mark['%FILE(zzzy)'] = 'gallery';
        unset($mark);

        $opportunity = $this->importFestivity($data);

        $marked = FestivityFiles::marked($opportunity);

        $this->assertSame([$this->lawAttachment($opportunity)->fileGroupName], array_keys($marked, FestivityFields::LAW_FILE, true));
        $this->assertSame(['avatar', 'downloads'], array_values(array_diff($marked, [FestivityFields::LAW_FILE])), 'Só os anexos do arquivo');
    }

    function testTheMarkDoesNotComeFromARequest()
    {
        $opportunity = $this->importFestivity();
        $before = FestivityFiles::marked($opportunity);

        $law = $this->lawAttachment($opportunity)->fileGroupName;
        $this->app->run($this->requestFactory->PATCH('opportunity', 'single', [$opportunity->id], [FestivityFiles::MARK => [$law => 'downloads'], 'shortDescription' => 'Festejos do Brasil']), false);

        $this->app->em->clear();
        $this->assertSame('Festejos do Brasil', $this->app->repo('Opportunity')->find($opportunity->id)->shortDescription, 'A requisição gravou');
        $this->assertNotSame([], $before);
        $this->assertSame($before, FestivityFiles::marked($this->app->repo('Opportunity')->find($opportunity->id)), 'Nem o saasSuperAdmin muda a marca');
    }

    // Importado, o arquivo monta a oportunidade dos festejos com o que a marca completa.
    function testTheImportBuildsTheFestivityOpportunity()
    {
        $opportunity = $this->importFestivity();
        $configuration = $opportunity->evaluationMethodConfiguration;

        $this->assertCount(6, $opportunity->registrationSteps);
        $this->assertSame('documentary', $configuration?->type?->id);
        $this->assertTrue((bool) $configuration->autoApplicationAllowed, 'A autoaplicação vem da marca');
        $this->assertTrue((bool) $opportunity->isContinuousFlow, 'O fluxo contínuo vem da marca');
        $this->assertTrue((bool) $opportunity->lastPhase->isContinuousFlow, 'Também na fase final');
        $this->assertTrue((bool) $opportunity->publishedRegistrations, 'O resultado sai publicado');
        $this->assertEmpty($opportunity->registrationLimitPerOwner, 'Sem limite por pessoa');
        $fields = [];
        $own = [];
        $profile = [];
        $byKey = [];
        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $config = (array) $field->config;
            if ($field->fieldType !== FestivityYearsField::SLUG && in_array($field->fieldType, array_map(fn ($type) => $type::SLUG, OwnFields::TYPES), true)) {
                $own[$field->fieldType] = $field;
            } elseif (isset($config[FestivityPublication::EVENT_KEY])) {
                $fields[$config[FestivityPublication::EVENT_KEY]] = $field->fieldName;
                $byKey[$config[FestivityPublication::EVENT_KEY]][] = $field;
            } elseif (isset($config['entityField'])) {
                $profile[$config['entityField']] = $field;
            }
        }
        $classification = $own[FestivityClassificationField::SLUG];
        $economy = $own[FestivityEconomyField::SLUG];
        $this->assertSame([true, 'Apresentação do Festejo'], [$classification->required, $classification->step->name], 'A classificação, obrigatória, na etapa 1');
        $this->assertSame(
            [false, 'Impacto Cultural, Social e Econômico', 2],
            [$economy->required, $economy->step->name, $this->position($opportunity, $economy)],
            'A economia criativa, opcional, abre a etapa 3'
        );
        $blocks = [
            'acessibilidade' => [FestivityFields::HAS_ACCESSIBILITY, FestivityAccessibilityField::SLUG, 11],
            'acolhimento' => [FestivityFields::HAS_SHELTER, FestivityShelterField::SLUG, 13],
        ];
        foreach ($blocks as $block => [$key, $type, $order]) {
            $question = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields[$key], strlen('field_')));
            $list = $own[$type];
            $this->assertSame(
                ['Impacto Cultural, Social e Econômico', $order, false, $block, $order + 1, true, $question->fieldName, 'Sim', $block],
                [$question->step->name, $this->position($opportunity, $question), $question->required, $question->config[Moderation::BLOCK] ?? null,
                    $this->position($opportunity, $list), $list->required, $list->conditionalField, $list->conditionalValue, $list->config[Moderation::BLOCK] ?? null],
                "{$block}: pergunta opcional e lista obrigatória no \"Sim\", em ordem depois do Ponto, no mesmo bloco"
            );
        }
        $this->assertEqualsCanonicalizing([
            'name', 'longDescription', FestivityFields::FIRST_YEAR, FestivityFields::EDITIONS, FestivityFields::SIZE,
            FestivityFields::VENUE, FestivityFields::TERRITORY, FestivityFields::LAW, FestivityFields::CULTURE_POINT,
            FestivityFields::CULTURE_POINT_NAME, FestivityFields::HAS_ACCESSIBILITY, FestivityFields::HAS_SHELTER,
            ...array_keys(FestivityFields::fundingSources()), ...array_map(fn ($key) => "{$key}Anos", array_keys(FestivityFields::fundingSources())),
            FestivityFields::PUBLIC_EMAIL, FestivityFields::PUBLIC_PHONE, FestivityFields::PRODUCER, FestivityFields::INSTITUTION,
            FestivityFields::INSTITUTION_IS_POINT, FestivityFields::CNPJ, ...FestivityFields::NETWORKS, FestivityFields::CONSENT, FestivityFields::WITH_MASTERS,
        ], array_keys($fields), 'Cada campo marcado com a chave do evento');
        $this->assertCount(1, $byKey[FestivityFields::PRODUCER]);
        [$producer] = $byKey[FestivityFields::PRODUCER];
        $this->assertSame(['Sobre o Realizador', 2, true], [$producer->step->name, $this->position($opportunity, $producer), $producer->required], 'O tipo de realizador abre a etapa');
        $conditions = fn (string $key) => array_map(fn ($field) => [$field->conditionalField, $field->conditionalValue, $field->required], $byKey[$key]);
        $this->assertEqualsCanonicalizing(
            array_map(fn ($type) => [$producer->fieldName, $type, true], FestivityFields::WITH_INSTITUTION),
            $conditions(FestivityFields::INSTITUTION),
            'Um nome de instituição obrigatório por tipo que pede'
        );
        $this->assertEqualsCanonicalizing(
            array_map(fn ($type) => [$producer->fieldName, $type, false], ['Pessoa Jurídica sem fins lucrativos', 'Grupo/Coletivo Cultural']),
            $conditions(FestivityFields::INSTITUTION_IS_POINT),
            'Um "é Ponto" opcional por tipo que pode ser Ponto de Cultura'
        );
        $this->assertEqualsCanonicalizing(
            array_map(fn ($type) => [$producer->fieldName, $type, true], FestivityFields::WITH_CNPJ),
            $conditions(FestivityFields::CNPJ),
            'Um CNPJ obrigatório por tipo que pede'
        );
        $orders = array_map(fn ($field) => $this->position($opportunity, $field), [...$byKey[FestivityFields::INSTITUTION], ...$byKey[FestivityFields::INSTITUTION_IS_POINT], ...$byKey[FestivityFields::CNPJ]]);
        sort($orders);
        $this->assertSame(range(3, 11), $orders, 'Os campos do realizador nas posições 3 a 11');
        $this->assertEqualsCanonicalizing(
            ['nomeCompleto', 'dataDeNascimento', 'emailPrivado', 'telefone1', 'genero', 'orientacaoSexual', 'raca', 'pessoaDeficiente', 'comunidadesTradicional', 'comunidadesTradicionalOutros'],
            array_keys($profile),
            'Os dados da pessoa responsável, no perfil'
        );
        $this->assertSame(['Sobre o Realizador', true], [$profile['nomeCompleto']->step->name, $profile['nomeCompleto']->required], 'O nome completo é obrigatório');
        $this->assertSame('Sobre o Realizador', $profile['genero']->step->name, 'Os marcadores sociais no fim da etapa do realizador');
        $section = array_values(array_filter(
            $opportunity->registrationFieldConfigurations,
            fn ($field) => $field->fieldType === 'section' && $field->title === 'Pessoa responsável'
        ))[0] ?? null;
        $this->assertStringContainsString('valem na hora', (string) $section?->description, 'A tela diz que os dados do perfil valem na hora');
        $this->assertSame(13, $this->position($opportunity, $section), 'A pessoa responsável depois do realizador');
        foreach ([FestivityFields::PUBLIC_EMAIL, FestivityFields::PUBLIC_PHONE] as $key) {
            $contact = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields[$key], strlen('field_')));
            $consent = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($contact->conditionalField, strlen('field_')));
            $this->assertSame(['checkbox', '1', true], [$consent->fieldType, $contact->conditionalValue, $contact->required], "{$key} só com o aceite");
        }
        // As fontes vêm depois da pergunta se o festejo conta ou já contou com fomento público.
        $order = 17;
        foreach (array_keys(FestivityFields::fundingSources()) as $key) {
            $question = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields[$key], strlen('field_')));
            $years = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields["{$key}Anos"], strlen('field_')));
            $this->assertSame(
                ['Impacto Cultural, Social e Econômico', $order, false, 'select', $order + 1, true, FestivityYearsField::SLUG, $question->fieldName, 'Sim'],
                [$question->step->name, $this->position($opportunity, $question), $question->required, $question->fieldType,
                    $this->position($opportunity, $years), $years->required, $years->fieldType, $years->conditionalField, $years->conditionalValue],
                "{$key}: pergunta opcional e anos obrigatórios no \"Sim\", em ordem depois do acolhimento"
            );
            $order += 2;
        }
        $visible = array_keys(array_filter((array) $opportunity->avaliableEvaluationFields, fn ($value) => $value === 'true'));
        $moderated = [
            'name', 'longDescription', FestivityFields::LAW, FestivityFields::CULTURE_POINT, FestivityFields::CULTURE_POINT_NAME,
            FestivityFields::HAS_ACCESSIBILITY, FestivityFields::HAS_SHELTER, FestivityFields::WITH_MASTERS,
        ];
        // Onde acontece: o país, o país informado fora do Brasil e o estado e a cidade; a região, não.
        $address = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => (((array) $field->config)['mdcBlock'] ?? null) === 'endereco'
            && (($field->fieldType === 'select' && !isset(((array) $field->config)['mdcAddress'])) || (((array) $field->config)['mdcAddress'] ?? null) === 'city')));
        $country = array_values(array_filter($address, fn ($field) => $field->fieldType === 'select'))[0];
        $otherCountry = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->conditionalField === $country->fieldName && $field->fieldType === 'text'))[0];
        $responsibleProof = array_values(array_filter($opportunity->registrationFileConfigurations, fn ($file) => $file->title === 'Comprovação responsável pelo festejo'))[0];
        $links = array_values(array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === 'links'))[0];
        $this->assertEqualsCanonicalizing(
            [
                'agentsSummary', ...array_map(fn ($field) => $field->fieldName, $own), ...array_map(fn ($key) => $fields[$key], $moderated),
                ...array_map(fn ($field) => $field->fieldName, $address), $otherCountry->fieldName, $links->fieldName,
                $this->lawAttachment($opportunity)->fileGroupName, $responsibleProof->fileGroupName,
            ],
            $visible,
            'Os moderados, pelos campos importados, visíveis à comissão'
        );
        $point = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields[FestivityFields::CULTURE_POINT_NAME], strlen('field_')));
        $this->assertSame([$fields[FestivityFields::CULTURE_POINT], 'Sim'], [$point->conditionalField, $point->conditionalValue], 'O nome do Ponto só no "Sim"');
    }

    // Cada etapa abre com uma seção, como no cadastro das mestras.
    function testEachStepIsDividedInSections()
    {
        $opportunity = $this->importFestivity();
        $sections = [];

        $steps = [...$opportunity->registrationSteps];
        usort($steps, fn ($a, $b) => $a->displayOrder <=> $b->displayOrder);

        foreach ($steps as $step) {
            $items = array_merge(
                array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->step->id === $step->id),
                array_filter($opportunity->registrationFileConfigurations, fn ($file) => $file->step->id === $step->id),
            );
            usort($items, fn ($a, $b) => $a->displayOrder <=> $b->displayOrder);
            $orders = array_map(fn ($item) => (int) $item->displayOrder, $items);
            $this->assertSame(array_values(array_unique($orders)), $orders, "{$step->name}: cada um numa posição");
            $this->assertSame('section', $items[0]->fieldType ?? null, "{$step->name} abre com uma seção");
            $sections[$step->name] = array_values(array_map(fn ($item) => $item->title, array_filter($items, fn ($item) => ($item->fieldType ?? null) === 'section')));
        }

        $this->assertSame([
            'Apresentação do Festejo' => ['Apresentação do festejo', 'História e porte'],
            'Localização' => ['Onde acontece o seu Festejo'],
            'Calendário e Agenda' => ['Calendário e Agenda'],
            'Impacto Cultural, Social e Econômico' => ['Economia da cultura', 'Reconhecimento e parcerias', 'Acessibilidade e acolhimento', 'Fontes de Fomento'],
            'Sobre o Realizador' => ['Quem realiza', 'Pessoa responsável', 'Marcadores Sociais'],
            'Apresentação e LGPD' => ['Apresentação e Portfólio', 'Termo de Responsabilidade (LGPD)'],
        ], $sections);
    }
}
